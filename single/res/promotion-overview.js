(() => {
  'use strict';
  const $ = id => document.getElementById(id);
  const endpoint = '/api/promotion/PromotionSettlementOverview.php';
  const names = {
    reward_amount:'推广收益', unsettled:'未结算合计', available:'未申请',
    review:'待审核', approved:'待打款', settled:'已结算'
  };
  const fields = Object.keys(names);
  const limit = 20;
  let report, rows = [], sortKey = 'unsettled', direction = -1, page = 1;
  let loadId = 0, detailId = 0, currentVenue;
  const el = (tag, text, cls) => {
    const node = document.createElement(tag);
    if (text !== undefined) node.textContent = text;
    if (cls) node.className = cls;
    return node;
  };
  // 金额由后端按分返回。页面筛选后也用整数分相加。
  function cents(value) {
    if (typeof value !== 'string' || !/^\d+\.\d{2}$/.test(value)) throw new Error('金额格式异常，请核对数据');
    return BigInt(value.replace('.', ''));
  }
  function fmt(amount) {
    const raw = String(amount).padStart(3, '0');
    return raw.slice(0, -2).replace(/\B(?=(\d{3})+(?!\d))/g, ',') + '.' + raw.slice(-2);
  }
  const money = value => fmt(cents(value));
  const sum = key => rows.reduce((s, r) => s + cents(r[key]), BigInt(0));
  const orders = () => rows.reduce((s, r) => s + r.order_count, 0);
  const period = data => data.start_date ? data.start_date + ' 至 ' + data.end_date : '截至 ' + data.end_date + ' 的全部历史';
  const threshold = () => report.threshold == null ? '门槛未配置' :
    (report.threshold === '0.00' ? '历史未申请收益须为正' : '提现门槛 ≥ ' + money(report.threshold) + ' 元');
  const badge = row => row.threshold_met == null ? '未配置' : (row.threshold_met ? '已达标' : '未达标');
  function button(text, click, disabled = false) {
    const b = el('button', text);
    b.type = 'button';
    b.disabled = disabled;
    b.addEventListener('click', click);
    return b;
  }
  function line(cell, str) { cell.append(el('small', str)); }
  function empty(body, n, text) {
    const td = el('td', text, 'empty');
    td.colSpan = n;
    body.insertRow().append(td);
  }
  function pager(box, total, size, num, change) {
    const last = Math.max(1, Math.ceil(total / size));
    box.replaceChildren(el('span', '共 ' + total + ' 条'));
    if (last === 1) return;
    box.append(button('首页', () => change(1), num === 1),
      button('上一页', () => change(num - 1), num === 1),
      el('span', num + ' / ' + last),
      button('下一页', () => change(num + 1), num >= last),
      button('末页', () => change(last), num >= last));
  }
  async function fetchData(args) {
    const response = await fetch(endpoint + '?' + new URLSearchParams(args), {credentials:'same-origin',cache:'no-store'});
    if (!response.ok) throw new Error('查询失败，请检查登录状态后刷新');
    const result = await response.json();
    if (result.code !== 200) throw new Error(result.msg || '查询失败，请刷新重试');
    return result.data;
  }
  function drawMetrics() {
    $('metrics').replaceChildren();
    for (const key of fields) {
      const n = rows.filter(r => r[key] !== '0.00').length;
      const cell = el('div', names[key], 'metric ' + key);
      cell.append(el('b', '¥' + fmt(sum(key))),
        el('small', key === 'reward_amount' ? orders().toLocaleString('zh-CN') + ' 笔订单' : n + ' 个场地'));
      $('metrics').append(cell);
    }
    $('count').textContent = rows.length + ' 个场地';
    $('rule').textContent = threshold() + (report.threshold == null ? '' : ' · ' + rows.filter(r => r.threshold_met).length + ' 个场地已达标');
  }
  function matches(row) {
    const q = $('search').value.trim().toLowerCase();
    if (q && String(row.venue_id) !== q && !row.venue_name.toLowerCase().includes(q)) return false;
    const stage = $('stage').value;
    if (stage === 'all') return true;
    if (stage === 'met') return row.threshold_met === true;
    if (stage === 'below') return row.threshold_met === false;
    if (stage === 'complete') return row.unsettled === '0.00' && row.settled !== '0.00';
    return row[stage] !== '0.00';
  }
  function draw(num) {
    page = num;
    const body = $('venues');
    body.replaceChildren();
    for (const row of rows.slice((num - 1) * limit, num * limit)) {
      const tr = body.insertRow();
      const site = tr.insertCell();
      site.append(el('strong', row.venue_name || '场地名称缺失'));
      line(site, 'ID ' + row.venue_id);
      for (const key of fields) {
        const td = tr.insertCell();
        td.textContent = money(row[key]);
        if (row[key] === '0.00') td.className = 'zero';
        else td.className = ({unsettled:'blue amount', approved:'orange', settled:'green amount', reward_amount:'amount'})[key] || '';
        if (key === 'reward_amount') line(td, row.order_count + ' 笔 · ¥' + money(row.order_amount));
        if (key === 'settled' && row.last_settled_at) {
          line(td, row.last_settled_at.slice(0,10));
          td.title = '最近结算 ' + row.last_settled_at;
        }
      }
      const status = tr.insertCell();
      status.append(el('span', badge(row), 'tag' + (row.threshold_met ? ' met' : '')));
      if (report.start_date || report.end_date !== report.through_date) {
        line(status, '历史 ¥' + money(row.history_available));
      } else if (row.threshold_met === false) {
        const minimum = report.threshold === '0.00' ? BigInt(1) : cents(report.threshold);
        line(status, '还差 ' + fmt(minimum - cents(row.history_available)));
      }
      const open = button('明细', () => showDetail(row));
      open.className = 'link';
      open.setAttribute('aria-label', '查看场地 ' + row.venue_id + ' 明细');
      tr.insertCell().append(open);
    }
    if (!rows.length) empty(body, 9, '没有符合筛选条件的推广收益');
    $('export').disabled = !rows.length;
    pager($('pages'), rows.length, limit, page, n => {
      draw(n);
      $('summary').scrollIntoView({block:'start'});
    });
  }
  function applyFilters() {
    if (!report) return;
    rows = report.list.filter(matches);
    const get = r => sortKey === 'venue_id' ? r.venue_id : cents(r[sortKey]);
    rows.sort((a,b) => {
      const x = get(a), y = get(b);
      return x === y ? a.venue_id - b.venue_id : (x > y ? direction : -direction);
    });
    document.querySelectorAll('[data-sort]').forEach(b => {
      b.parentElement.removeAttribute('aria-sort');
      if (b.dataset.sort === sortKey) b.parentElement.setAttribute('aria-sort', direction > 0 ? 'ascending' : 'descending');
    });
    drawMetrics();
    draw(1);
  }
  async function load() {
    const seq = ++loadId;
    const start = $('start').value, end = $('end').value;
    report = null;
    rows = [];
    $('report').hidden = true;
    $('export').disabled = true;
    $('message').hidden = false;
    $('message').className = '';
    $('message').textContent = '正在读取推广结算数据…';
    $('period').textContent = '按收益归属日汇总已入账的推广收益';
    try {
      const data = await fetchData({action:'summary',start_date:start,end_date:end});
      if (seq !== loadId) return;
      report = data;
      $('start').max = $('end').max = data.through_date;
      $('period').textContent = period(data) + '  ·  按收益归属日统计  ·  更新于 ' + data.as_of;
      $('info').textContent = '按场地截至 ' + data.through_date + ' 的全部历史未申请收益判断是否达标，日期筛选不影响门槛判断。';
      for (const item of $('stage').options) {
        if (['met','below'].includes(item.value)) item.disabled = data.threshold == null;
      }
      if ($('stage').selectedOptions[0].disabled) $('stage').value = 'all';
      applyFilters();
      $('message').hidden = true;
      $('report').hidden = false;
    } catch (e) {
      if (seq !== loadId) return;
      $('message').className = 'error';
      $('message').textContent = e.message + ' ';
      $('message').append(button('重置并重试', reset));
    }
  }
  function reset() {
    $('search').value = $('start').value = $('end').value = '';
    $('stage').value = 'all';
    sortKey = 'unsettled'; direction = -1;
    load();
  }
  function showDetail(row) {
    currentVenue = row;
    $('detail-title').textContent = (row.venue_name || '场地') + '（' + row.venue_id + '）推广订单';
    $('dates').textContent = period(report) + ' · 收益归属日';
    $('state').value = 'all';
    $('detail').showModal();
    loadDetail(1);
  }
  async function loadDetail(num) {
    const seq = ++detailId;
    const body = $('orders');
    body.replaceChildren();
    $('detail-pages').replaceChildren();
    $('detail-sum').textContent = '查询中…';
    try {
      const data = await fetchData({action:'detail',venue_id:currentVenue.venue_id,state:$('state').value,
        start_date:report.start_date,end_date:report.end_date,page:num});
      if (seq !== detailId) return;
      if (!data.list.length && num > 1) return loadDetail(1);
      $('detail-sum').textContent = data.total + ' 笔订单 · 推广收益 ¥' + money(data.reward_amount);
      for (const row of data.list) {
        const tr = body.insertRow();
        const order = tr.insertCell();
        order.textContent = row.reward_date;
        line(order, row.order_id);
        const venue = tr.insertCell();
        venue.textContent = row.consumer_name || '—';
        line(venue, 'ID ' + row.consumer_venue_id);
        tr.insertCell().textContent = money(row.order_amount);
        tr.insertCell().textContent = money(row.reward_amount);
        tr.insertCell().append(el('span', names[row.state] || '待核对', 'tag ' + row.state));
        tr.insertCell().textContent = row.request_id ? 'TG' + row.request_id : '—';
        const batch = tr.insertCell();
        batch.textContent = row.settlement_no || '—';
        if (row.settled_at) line(batch, row.settled_at);
      }
      if (!data.list.length) empty(body, 7, '本账期内没有该状态的订单');
      body.closest('.scroll').scrollTop = 0;
      pager($('detail-pages'), data.total, data.page_size, num, loadDetail);
    } catch (e) {
      if (seq !== detailId) return;
      $('detail-sum').textContent = '查询失败';
      body.replaceChildren();
      empty(body, 7, e.message);
      $('detail-pages').append(button('重新查询', () => loadDetail(num)));
    }
  }
  function exportRows() {
    if (!report || !rows.length) return;
    if (!window.XLSX) return alert('Excel 组件未加载，请刷新后再试');
    const xl = window.XLSX;
    const header = ['场地 ID','推广场地','订单数','订单金额',...Object.values(names),'历史未申请','门槛判断','最近结算时间'];
    const amountFields = ['order_amount',...fields,'history_available'];
    const lines = rows.map(r => [r.venue_id, r.venue_name, r.order_count, ...amountFields.map(k => Number(r[k])),
      badge(r), r.last_settled_at || '']);
    const totals = ['', '合计', orders(), ...amountFields.map(k => Number(sum(k))/100)];
    const sheet = xl.utils.aoa_to_sheet([header, ...lines, totals]);
    sheet['!cols'] = header.map((h,i) => ({wch:i === 1 ? 28 : i === 12 ? 22 : 16}));
    for (let i = 1; i <= lines.length+1; i++) for (let j = 3; j <= 10; j++) {
      sheet[xl.utils.encode_cell({r:i,c:j})].z = '#,##0.00';
    }
    const notes = xl.utils.aoa_to_sheet([
      ['统计账期',period(report)],['统计时间',report.as_of],['筛选场地',$('search').value.trim() || '全部'],
      ['筛选条件',$('stage').selectedOptions[0].textContent],['提现门槛',threshold()],
      ['门槛口径','截至 ' + report.through_date + ' 的历史未申请收益，不受所选账期影响。'],
      ['金额口径','按收益归属日统计当前状态，单位为元。未结算合计为未申请、待审核和待打款之和。'],
      ['结算时间','最近结算时间仅统计所选账期内收益的结算记录。']
    ]);
    notes['!cols'] = [{wch:20},{wch:100}];
    const book = xl.utils.book_new();
    xl.utils.book_append_sheet(book, sheet, '推广结算一览表');
    xl.utils.book_append_sheet(book, notes, '筛选及统计说明');
    xl.writeFile(book, '推广结算一览表_' + (report.start_date || '历史') + '_' + report.end_date + '.xlsx');
  }
  $('search').addEventListener('input', applyFilters);
  $('stage').addEventListener('change', applyFilters);
  ['start','end'].forEach(id => $(id).addEventListener('change', () => {
    const input = $(id);
    if (!input.validity.valid || ($('start').value && $('end').value && $('start').value > $('end').value)) {
      input.value = id === 'start' ? report.start_date : (report.end_date === report.through_date ? '' : report.end_date);
      alert('开始日期不能晚于结束日期，且最晚可选 ' + report.through_date);
      return;
    }
    load();
  }));
  $('refresh').addEventListener('click', load);
  $('reset').addEventListener('click', reset);
  $('export').addEventListener('click', exportRows);
  document.querySelectorAll('[data-sort]').forEach(b => b.addEventListener('click', () => {
    const key = b.dataset.sort;
    direction = sortKey === key ? -direction : (key === 'venue_id' ? 1 : -1);
    sortKey = key;
    applyFilters();
  }));
  $('close').addEventListener('click', () => $('detail').close());
  $('detail').addEventListener('close', () => { detailId++; $('orders').replaceChildren(); });
  $('state').addEventListener('change', () => loadDetail(1));
  load();
})();
