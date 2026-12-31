(() => {
  'use strict';
  const root = document.getElementById('promotion-withdrawal');
  if (!root) return;

  const endpoint = '/api/pay/PromotionWithdrawal.php';
  const statuses = {pending: '待审核', approved: '待打款', paid: '已打款 · 已结算', rejected: '已驳回'};
  const pageSize = 5;
  let busy = false;
  function el(tag, cls, text) {
    const node = document.createElement(tag);
    if (cls) node.className = cls;
    if (text != null) node.textContent = text;
    return node;
  }

  function button(text, onClick, cls = 'pw-link') {
    const btn = el('button', cls, text);
    btn.type = 'button';
    btn.addEventListener('click', onClick);
    return btn;
  }

  // 展示和提交都保留接口的十进制金额，不用前端汇总订单或重算比例。
  function amount(value) {
    const match = /^(\d+)(?:\.(\d{1,2}))?$/.exec(String(value));
    return match ? match[1] + '.' + ((match[2] || '') + '00').slice(0, 2) : '';
  }
  const money = value => amount(value) ? '¥' + amount(value) : '—';
  const venue = d => [d.venue_id, d.venue_name].filter(Boolean).join(' / ');
  const period = d => !d.start_date || !d.end_date ? '' :
    (d.start_date === d.end_date ? d.start_date : d.start_date + ' 至 ' + d.end_date);

  async function api(query, payload) {
    const config = {
      credentials: 'same-origin', cache: 'no-store',
      headers: {'X-Requested-With': 'XMLHttpRequest'}
    };
    if (payload) {
      config.method = 'POST';
      config.headers['Content-Type'] = 'application/json';
      config.body = JSON.stringify(payload);
    }
    let response, result;
    try {
      response = await fetch(endpoint + query, config);
      result = await response.json();
    } catch (_) {
      throw new Error(payload ? '暂时无法确认申请结果，请先核对下方记录，切勿重复提交。' : '未能读取推广收益，请刷新后重试。');
    }
    if (!response.ok || !result || Number(result.code) !== 200 || !result.data) {
      const err = new Error((result && result.msg) || (payload ? '请先核对推广提现记录，再确认是否需要申请。' : '推广收益查询失败。'));
      err.code = result && Number(result.code);
      throw err;
    }
    return result.data;
  }

  function pager(container, page, pages, go) {
    if (pages <= 1) return;
    const nav = el('div', 'pw-pager');
    const back = button('上一页', () => go(page - 1), 'pw-plain');
    const next = button('下一页', () => go(page + 1), 'pw-plain');
    back.disabled = page <= 1;
    next.disabled = page >= pages;
    nav.append(back, el('span', '', page + ' / ' + pages), next);
    container.append(nav);
  }

  async function loadOrders(panel, id, page) {
    panel.textContent = '正在读取订单明细…';
    try {
      const data = await api('?action=detail&id=' + encodeURIComponent(id) + '&page=' + page);
      if (!Array.isArray(data.list)) throw new Error('未能读取订单明细。');
      panel.textContent = '';
      panel.append(el('strong', '', '订单明细（' + data.total + ' 笔）'));
      for (const row of data.list) {
        const order = el('div', 'pw-order');
        const info = el('div');
        info.append(el('div', 'pw-order-id', '订单号 ' + row.order_id),
          el('span', 'pw-muted', row.reward_date + ' · 消费 ' + money(row.order_amount)));
        order.append(info, el('strong', 'pw-income', '收益 ' + money(row.reward_amount)));
        panel.append(order);
      }
      pager(panel, Number(data.page), Number(data.pages), next => {
        loadOrders(panel, id, next);
        panel.scrollIntoView({block: 'nearest'});
      });
    } catch (error) {
      panel.textContent = error.message;
      panel.append(button('重新加载', () => loadOrders(panel, id, page)));
    }
  }

  function record(item) {
    const row = el('article', 'pw-record');
    const title = el('div', 'pw-line');
    const status = Object.prototype.hasOwnProperty.call(statuses, item.status) ? item.status : '';
    title.append(el('strong', '', '申请 TG' + item.id + '　' + money(item.reward_amount)),
      el('span', 'pw-tag pw-' + status, statuses[status] || '状态待核实'));
    const meta = el('div', 'pw-meta');
    meta.append(el('span', '', '申请时间 ' + item.created_at),
      el('span', '', '账期 ' + (period(item) || '—') + ' · ' + item.order_count + ' 笔'),
      el('span', '', '订单总额 ' + money(item.order_amount)));
    if (item.reviewed_at) meta.append(el('span', '', '审批时间 ' + item.reviewed_at));
    if (item.rejected_at) meta.append(el('span', '', '驳回时间 ' + item.rejected_at));
    if (status === 'paid') {
      meta.append(el('span', 'pw-income', '实付 ' + money(item.actual_amount)));
      if (item.paid_at) meta.append(el('span', '', '打款时间 ' + item.paid_at));
    }
    if (item.settlement_no) meta.append(el('span', '', '结算单号 ' + item.settlement_no));
    row.append(title, meta);
    if (status === 'rejected') row.append(el('p', 'pw-error', '驳回原因　' + (item.reject_reason || '未填写')));
    const panel = el('div', 'pw-orders');
    panel.hidden = true;
    const toggle = button('查看订单明细', () => {
      panel.hidden = !panel.hidden;
      toggle.textContent = panel.hidden ? '查看订单明细' : '收起明细';
      toggle.setAttribute('aria-expanded', String(!panel.hidden));
      if (!panel.hidden && !panel.hasChildNodes()) loadOrders(panel, item.id, 1);
    });
    toggle.setAttribute('aria-expanded', 'false');
    row.append(toggle, panel);
    return row;
  }

  function history(records) {
    const section = el('section', 'pw-history pw-panel');
    const title = el('h2', '', '推广提现记录（' + records.length + '）');
    const rows = el('div');
    section.append(title, rows);
    const list = records.slice().sort((a, b) => Number(b.id) - Number(a.id));
    function draw(page) {
      rows.textContent = '';
      const start = (page - 1) * pageSize;
      list.slice(start, start + pageSize).forEach(item => rows.append(record(item)));
      pager(rows, page, Math.ceil(list.length / pageSize), next => {
        draw(next);
        title.scrollIntoView({block: 'nearest'});
      });
    }
    if (list.length) draw(1);
    else rows.append(el('p', 'pw-empty', '暂无推广提现记录'));
    return section;
  }

  function confirmAll(d) {
    if (busy) return;
    const fields = [
      ['推广场地', venue(d)],
      ['收款账户', [d.account_type, d.account_name, d.masked_account].filter(Boolean).join('　')],
      ['收益账期', period(d) || '—'],
      ['订单笔数', d.available_count + ' 笔'],
      ['预计到账', money(d.available_amount)]
    ];
    const hint = '一次提取以上全部推广收益，免手续费。提交后等待审核，打款后自动结算。';
    const dialog = el('dialog', 'pw-dialog');
    if (typeof dialog.showModal !== 'function') {
      if (window.confirm(['确认推广收益提现', ...fields.map(parts => parts.join('　')), hint].join('\n'))) submit(d);
      return;
    }
    dialog.setAttribute('aria-label', '确认推广收益提现');
    dialog.append(el('h3', '', '确认推广收益提现'));
    for (const [label, value] of fields) {
      const line = el('div', label === '预计到账' ? 'pw-field pw-total' : 'pw-field');
      line.append(el('span', 'pw-muted', label), el('strong', '', value));
      dialog.append(line);
    }
    const footer = el('div', 'pw-actions');
    const cancel = button('取消', () => dialog.close(), 'pw-plain');
    cancel.autofocus = true;
    footer.append(cancel, button('确认申请', () => {
      dialog.close();
      submit(d);
    }, 'pw-primary'));
    dialog.append(el('p', 'pw-muted', hint), footer);
    dialog.addEventListener('close', () => dialog.remove(), {once: true});
    root.append(dialog);
    dialog.showModal();
  }

  const header = el('header', 'pw-line pw-header');
  const links = el('div', 'pw-actions');
  const ledger = el('a', 'pw-link', '推广收益流水');
  ledger.href = '/res/Promotion_Reward.html';
  const reload = button('刷新', () => refresh());
  links.append(ledger, reload);
  header.append(el('h1', '', '推广提现申请'), links);
  const notice = el('div');
  notice.setAttribute('role', 'status');
  const body = el('div', 'pw-body');
  root.append(header, notice, body);

  function render(d) {
    if (!Array.isArray(d.list) || !amount(d.available_amount) ||
        !Number.isInteger(Number(d.available_count)) || d.available_count == null) {
      throw new Error('推广收益数据不完整，请刷新后核实。');
    }
    const card = el('section', 'pw-panel');
    const venueRow = el('div', 'pw-line pw-venue');
    venueRow.append(el('strong', '', venue(d)), el('span', 'pw-tag pw-paid', '全额到账 · 免手续费'));
    card.append(venueRow);
    const summary = el('div', 'pw-summary');
    for (const [label, value] of [
      ['未申请收益', d.available_amount], ['申请中', d.held_amount], ['已结算', d.settled_amount]
    ]) {
      const metric = el('div', 'pw-metric');
      metric.append(el('span', '', label), el('strong', '', money(value)));
      summary.append(metric);
    }
    const apply = button('全部提现', () => confirmAll(d), 'pw-primary');
    const payee = el('div', 'pw-payee');
    payee.append(el('span', 'pw-muted', '收款账户'));
    if (d.masked_account) {
      payee.append(el('strong','',[d.account_type,d.account_name,d.masked_account].filter(Boolean).join('　')));
    } else {
      const bind = el('a','pw-link','绑定提现账号 ›');
      bind.href = '/res/paybind.html';
      payee.append(bind);
    }
    card.append(summary, payee);
    const canApply = d.threshold_met === true && Number(d.available_count) > 0 && Number(d.available_amount) > 0;
    const incomplete = !d.venue_id || !d.request_key || !d.snapshot || !d.masked_account;
    const reason = d.blocked_reason || (!d.threshold_hint ? '请刷新并核对提现门槛。' : '') || (canApply && incomplete ? '申请信息不完整，请刷新并核对收款账户。' : '');
    apply.disabled = !canApply || Boolean(reason);
    const action = el('div', 'pw-line pw-apply');
    const description = el('div');
    const span = period(d);
    description.append(el('strong', '', (span ? span + ' · ' : '') + d.available_count + ' 笔未申请订单'),
      el('p', 'pw-muted', '仅统计截至昨日已入账的收益，不含当日预估。'));
    action.append(description, apply);
    card.append(action);
    if (d.threshold_hint) card.append(el('p', d.threshold_met ? 'pw-rule' : 'pw-note', d.threshold_hint));
    if (reason && reason !== d.threshold_hint && (d.available_count > 0 || !d.masked_account)) {
      card.append(el('p', 'pw-note', reason));
    }
    body.textContent = '';
    body.append(card, history(d.list));
  }

  async function submit(d) {
    if (busy) return;
    busy = true;
    reload.disabled = true;
    body.textContent = '';
    notice.className = 'pw-note';
    notice.textContent = '正在提交推广提现申请，请勿重复操作。';
    try {
      const data = await api('', {action: 'apply', venue_id: d.venue_id,
        expected_amount: amount(d.available_amount), snapshot: d.snapshot, request_key: d.request_key});
      notice.className = 'pw-note pw-success';
      notice.textContent = '推广提现申请 TG' + data.id + ' 已提交，预计到账 ' + money(data.actual_amount) + '，请等待审核。';
    } catch (error) {
      notice.className = 'pw-note pw-error';
      notice.textContent = error.message;
    }
    busy = false;
    // 无论提交结果如何，只读刷新余额与记录，绝不自动重发申请。
    await refresh(true);
  }

  async function refresh(keepNotice = false) {
    if (busy) return;
    busy = true;
    reload.disabled = true;
    if (!keepNotice) notice.textContent = '';
    body.textContent = '正在读取推广收益…';
    try {
      const data = await api('?action=preview');
      render(data);
    } catch (error) {
      body.textContent = '';
      body.append(el('p', 'pw-error', error.message));
    } finally {
      busy = false;
      reload.disabled = false;
    }
  }

  window.addEventListener('pageshow', e => { if (e.persisted) refresh(); });
  refresh();
})();
