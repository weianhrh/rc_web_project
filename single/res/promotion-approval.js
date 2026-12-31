(function () {
    'use strict';

    const root = document.getElementById('promotion-approval');
    const filter = document.getElementById('pa-filter');
    const refresh = document.getElementById('pa-refresh');
    const excel = document.getElementById('pa-export');
    const summary = document.getElementById('pa-summary');
    const result = document.getElementById('pa-result');
    const list = document.getElementById('withdrawal-records');
    const type = document.getElementById('pa-type');
    const jump = document.getElementById('pa-jump');
    const regularExcel = document.getElementById('regular-export');
    const regularError = document.getElementById('regular-error');
    const promoError = document.getElementById('pa-error');
    let regular = [];
    const pages = document.getElementById('pa-pages');
    const api = '/api/pay/PromotionWithdrawal.php';
    const labels = {pending: '待审核', approved: '待打款', paid: '已打款', rejected: '已驳回'};
    const perPage = 10;
    let queue = [];
    let current = 1;
    let busy = false;

    function node(tag, text, style) {
        const item = document.createElement(tag);
        if (text != null) item.textContent = String(text);
        if (style) item.className = style;
        return item;
    }

    function button(title, handler, style) {
        const item = node('button', title, style);
        item.type = 'button';
        item.addEventListener('click', handler);
        return item;
    }

    function amount(value) {
        const match = /^(\d+)(?:\.(\d{1,2})0*)?$/.exec(String(value));
        if (!match) throw new Error('金额格式异常，请刷新核实。');
        return match[1] + '.' + (match[2] || '').padEnd(2, '0');
    }

    function remark(row) {
        const value = String(row.remarks || '').trim();
        return value.includes('推广提现申请') ? value : '推广提现申请' + (value ? ' · ' + value : '');
    }

    function notify(text, error) {
        result.textContent = text;
        result.hidden = !text;
        result.className = error ? 'pa-error' : '';
    }

    function lock(active) {
        busy = active;
        filter.disabled = type.disabled = refresh.disabled = excel.disabled = regularExcel.disabled = active;
        list.querySelectorAll('.pa-actions button, .record-item > button').forEach(item => { item.disabled = active; });
        root.setAttribute('aria-busy', String(active));
    }

    async function request(query, body) {
        const options = {cache: 'no-store', credentials: 'same-origin'};
        if (body) {
            options.method = 'POST';
            options.headers = {'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest'};
            options.body = JSON.stringify(body);
        }
        const response = await fetch(api + (query ? '?' + new URLSearchParams(query) : ''), options);
        let payload;
        try { payload = await response.json(); }
        catch (e) { throw new Error('服务器响应异常，请刷新核实。'); }
        if (!response.ok || !payload || Number(payload.code) !== 200) {
            const error = new Error((payload && payload.msg) || '操作失败，请刷新核实。');
            error.code = Number(payload && payload.code) || response.status;
            throw error;
        }
        if (query && ['queue', 'detail'].includes(query.action) && (!payload.data || !Array.isArray(payload.data.list))) {
            throw new Error('返回记录不完整，请刷新核实。');
        }
        return payload.data;
    }

    // 门槛与审批队列分别请求，切换列表、审批和刷新时保留未提交的输入。
    function setupThreshold() {
        const part = name => document.getElementById('pa-threshold-' + name);
        const currentRule = part('current');
        const meta = part('meta');
        const message = part('message');
        const edit = part('edit');
        const form = part('form');
        const input = part('input');
        const save = part('save');
        const cancel = part('cancel');
        const reload = part('reload');
        let state = null;
        let working = false;

        function notice(text, failed) {
            message.textContent = text;
            message.hidden = !text;
            message.className = failed ? 'pa-error' : '';
        }

        function disable(active) {
            working = active;
            input.disabled = cancel.disabled = reload.disabled = active;
            save.disabled = edit.disabled = active || !state;
            reload.hidden = !!state;
        }

        function money(value) {
            const raw = String(value).trim().replace(/^0+(?=\d)/, '');
            if (!/^\d{1,9}(?:\.\d{1,2})?$/.test(raw)) {
                throw new Error('请输入 0 至 999999999.99 之间的金额，最多两位小数。');
            }
            return amount(raw);
        }

        function show(data) {
            const revision = Number(data && data.revision);
            if (!Number.isSafeInteger(revision) || revision < 1) throw new Error('门槛版本无效。');
            state = {revision, threshold: money(data.threshold)};
            currentRule.textContent = state.threshold === '0.00' ? '0.00 元（须有正收益）' : '≥ ' + state.threshold + ' 元';
            meta.textContent = [data.updated_by, data.updated_at].filter(Boolean).join(' · ');
        }

        function invalidate(text) {
            state = null;
            currentRule.textContent = '待核实';
            meta.textContent = '';
            notice(text, true);
        }

        async function read() {
            if (working) return;
            disable(true);
            notice('正在读取最新门槛…');
            try {
                show(await request({action: 'threshold'}));
                notice(form.hidden ? '' : '已读取最新门槛。保留了你的输入，请对照当前门槛后再保存。');
            } catch (e) {
                invalidate('门槛读取失败。' + e.message);
            } finally {
                disable(false);
            }
        }

        edit.addEventListener('click', () => {
            if (working || !state) return;
            input.value = state.threshold;
            edit.hidden = true;
            form.hidden = false;
            notice('');
            input.focus();
            input.select();
        });
        cancel.addEventListener('click', () => {
            form.hidden = true;
            edit.hidden = false;
            if (!state) read();
            else notice('');
        });
        form.addEventListener('submit', async event => {
            event.preventDefault();
            if (working || !state || form.hidden) return;
            let threshold;
            try { threshold = money(input.value); }
            catch (e) { notice(e.message, true); input.focus(); return; }
            if (threshold === state.threshold) {
                notice('输入金额与当前门槛相同，无需保存。');
                return;
            }
            const rule = threshold === '0.00' ? '有正收益即可申请。' : '未申请收益满 ' + threshold + ' 元即可申请。';
            if (!window.confirm('确认将全部场地的推广提现门槛从 ' + state.threshold + ' 元改为 ' + threshold +
                ' 元？\n\n' + rule + '已提交的申请不受影响。')) return;
            disable(true);
            notice('正在保存门槛…');
            try {
                show(await request(null, {action: 'set_threshold', threshold, expected_revision: state.revision}));
                form.hidden = true;
                edit.hidden = false;
                notice('门槛已保存，对所有场地的新申请生效。');
            } catch (e) {
                invalidate(e.code === 409
                    ? '门槛已被其他管理员修改。你的输入已保留，请重新读取门槛后核对。'
                    : '保存结果未确认。' + e.message + ' 请重新读取门槛，核对后再操作。');
            } finally {
                disable(false);
            }
        });
        reload.addEventListener('click', read);
        refresh.addEventListener('click', () => { if (form.hidden) read(); });
        read();
    }

    function pager(page, totalPages, load) {
        const bar = node('div', null, 'pa-pager');
        const prev = button('上一页', () => load(page - 1));
        const next = button('下一页', () => load(page + 1));
        prev.disabled = page <= 1;
        next.disabled = page >= totalPages;
        bar.append(prev, node('span', page + ' / ' + totalPages), next);
        return bar;
    }

    async function showDetail(panel, row, page) {
        panel.textContent = '正在读取关联订单…';
        try {
            const data = await request({action: 'detail', id: row.id, page});
            const table = node('table');
            const header = table.createTHead().insertRow();
            ['收益日期', '订单号', '订单金额（元）', '推广收益（元）'].forEach(label => {
                header.appendChild(node('th', label));
            });
            const body = table.createTBody();
            data.list.forEach(line => {
                const tr = body.insertRow();
                [line.reward_date, line.order_id, amount(line.order_amount), amount(line.reward_amount)].forEach(value => {
                    tr.appendChild(node('td', value));
                });
            });
            panel.textContent = '';
            panel.append(node('p', '备注：' + remark(row) + '　共关联 ' + data.total + ' 笔订单', 'pa-hint'), table);
            if (Number(data.pages) > 1) {
                panel.appendChild(pager(Number(data.page), Number(data.pages), n => showDetail(panel, row, n)));
            }
        } catch (e) {
            panel.textContent = '';
            panel.append(node('p', e.message, 'pa-error'), button('重试', () => showDetail(panel, row, page)));
        }
    }

    function formatVenueLevel(level) {
        level = (level || '未评级').toString().trim();
        if (!level) return '未评级';
        return level === '未评级' || level.endsWith('级') ? level : `${level}级`;
    }

    function formatVenueName(record) {
        const venueName = record.venue_name || '-';
        const venueId = record.venue_id || '-';
        const venueLevel = formatVenueLevel(record.venue_level);
        const snapshot = (record.remarks || '').match(/提现评级快照：场地评级=([SABCD])级(?:，|$)/);
        if (snapshot && formatVenueLevel(snapshot[1]) !== venueLevel) {
            return `${venueName}（本笔按${formatVenueLevel(snapshot[1])}结算，当前${venueLevel}，ID:${venueId}）`;
        }
        return `${venueName}（${venueLevel}，ID:${venueId}）`;
    }


    const regularType = row => row.withdrawal_type === 'gift' ? 'gift' : 'normal';
    const regularStatus = row => ['待处理', '已处理', '已打款'][Number(row.application_status)] || '拒绝';

    // 共用卡片样式，按数据来源分别绑定按钮。同号的普通单和 TG 单互不影响。
    function createRecord(kind, id, accountName, venueName, typeLabel) {
        const entry = node('article', null, 'record-item');
        entry.dataset.type = kind;
        entry.dataset.number = String(id);
        entry.append(node('span', '提现编号：' + id, 'record-title'),
            node('span', '账户姓名：' + (accountName || '—')),
            node('span', '场地名称：' + venueName),
            node('span', '提现类型：' + typeLabel, 'record-focus'));
        return entry;
    }

    function regularCard(row) {
        const kind = regularType(row);
        const entry = createRecord(kind, row.id, row.account_name, formatVenueName(row),
            kind === 'gift' ? '礼物提现' : '普通提现');
        entry.append(
            node('span', '账户类型：' + (row.account_type || '—')),
            node('span', '实际打款：' + row.actual_amount + ' 元', 'record-focus'),
            node('span', '提现账号：' + (row.withdrawal_account || '—')),
            node('span', '提现金额：' + row.withdrawal_amount + ' 元'),
            node('span', '技术服务费：' + row.technical_service_fee + ' 元'),
            node('span', '提现手续费：' + row.withdrawal_fee + ' 元'),
            node('span', '申请时间：' + row.application_time),
            node('span', '申请状态：' + regularStatus(row)),
            node('span', '打款状态：' + (Number(row.payout_status) === 0 ? '未打款' : '已打款'))
        );
        const change = button('修改申请状态', () => modifyRegular(row, 'application'), 'action-button');
        const payout = button('修改打款状态', () => modifyRegular(row, 'payout'), 'action-button');
        change.dataset.action = 'application';
        payout.dataset.action = 'payout';
        entry.append(change, payout);
        return entry;
    }

    async function fetchRegular() {
        const response = await fetch('/api/pay/getpaylist.php', {credentials:'same-origin',cache:'no-store'});
        const data = await response.json();
        if (!response.ok || Number(data.code) !== 0 || !Array.isArray(data.data)) {
            throw new Error(data.msg || '未能获取普通及礼物提现记录');
        }
        return data.data.sort((a,b) =>
            String(a.account_name || '').localeCompare(String(b.account_name || ''), 'zh-Hans-CN'));
    }

    // 普通及礼物仍由原来的状态接口处理。
    async function modifyRegular(row, action) {
        if (busy || !regular.includes(row)) return;
        const application = action === 'application';
        const endpoint = application ? 'modifyApplicationStatus.php' : 'modifyPayoutStatus.php';
        const now = Number(application ? row.application_status : row.payout_status);
        const next = now === 0 ? 1 : (application && now === 1 ? 2 : 0);
        const title = application ? '申请状态' : '打款状态';
        lock(true);
        notify('');
        try {
            const response = await fetch('/api/pay/' + endpoint, {
                method:'POST', credentials:'same-origin',
                headers:{'Content-Type':'application/x-www-form-urlencoded; charset=UTF-8'},
                body:new URLSearchParams({id:row.id, status:next}).toString()
            });
            const data = await response.json();
            if (!response.ok || Number(data.code) !== 0) throw new Error(data.msg || '请核实当前状态');
            window.alert((row.account_name || '') + '的' + title + '修改成功');
        } catch (e) {
            window.alert(title + '修改未确认，请核对最新记录。' + e.message);
        }
        await load(current);
    }

    function card(row) {
        const entry = createRecord('promotion', 'TG' + row.id, row.account_name,
            (row.venue_name || '—') + '（ID:' + row.venue_id + '）', '推广提现');
        const paid = row.status === 'paid';
        const rejected = row.status === 'rejected';
        const payoutLabel = paid ? '实际打款' : rejected ? '驳回金额' : '应打款金额';
        entry.append(
            node('span', '账户类型：' + (row.account_type || '—')),
            node('span', payoutLabel + '：' + amount(row.actual_amount) + ' 元', 'record-focus'),
            node('span', '提现账号：' + (row.withdrawal_account || '—'))
        );
        if (row.bank_name) entry.append(node('span', '开户行：' + row.bank_name));
        entry.append(
            node('span', '提现金额：' + amount(row.reward_amount) + ' 元'),
            node('span', '技术服务费：0.00 元'),
            node('span', '提现手续费：0.00 元'),
            node('span', '申请时间：' + row.created_at),
            node('span', '申请状态：' + (labels[row.status] || '待核实')),
            node('span', '打款状态：' + (paid ? '已打款' : rejected ? '已驳回，未打款' : '未打款')),
            node('span', '备注：' + remark(row), 'pa-remark'),
            node('span', '收益账期：' + row.start_date + ' 至 ' + row.end_date),
            node('span', '关联订单：' + row.order_count + ' 笔，订单金额 ' + amount(row.order_amount) + ' 元')
        );
        if (row.reviewed_at) entry.append(node('span', '审核人：' + (row.reviewer_name || '—') + ' · ' + row.reviewed_at));
        if (rejected) entry.append(node('span', '驳回原因：' + (row.reject_reason || '—')));
        if (paid) {
            entry.append(node('span', '打款登记人：' + (row.payer_name || '—') + ' · ' + row.paid_at),
                node('span', '结算批次：' + (row.settlement_no || '—')));
        }
        if (!rejected && Number(row.reward_amount) > Number(row.order_amount)) {
            entry.append(node('p', '推广收益高于关联订单总额，请核对原始订单和收益明细。', 'pa-warning'));
        }
        const actions = node('div', null, 'pa-actions');
        const detail = node('div', null, 'pa-detail');
        detail.hidden = true;
        const toggle = button('查看明细', () => {
            detail.hidden = !detail.hidden;
            toggle.textContent = detail.hidden ? '查看明细' : '收起明细';
            toggle.setAttribute('aria-expanded', String(!detail.hidden));
            if (!detail.hidden && !detail.hasChildNodes()) showDetail(detail, row, 1);
        });
        toggle.setAttribute('aria-expanded', 'false');
        actions.appendChild(toggle);
        if (row.status === 'pending' || row.status === 'approved') {
            actions.appendChild(button('驳回', () => decide(row, 'reject'), 'pa-reject'));
            if (row.status === 'pending') {
                actions.appendChild(button('审核通过', () => decide(row, 'approve'), 'pa-main'));
            } else {
                actions.appendChild(button('确认已打款', () => decide(row, 'pay'), 'pa-main'));
            }
        }
        entry.append(actions, detail);
        if (row.status === 'approved') entry.append(node('p',
            '请核对银行流水，实际转账成功后再确认。确认会自动结算本次收益，系统不会发起转账。','pa-hint'));
        return entry;
    }

    function draw(page) {
        const kind = type.value;
        const showRegular = kind !== 'promotion';
        const showPromo = kind === 'all' || kind === 'promotion';
        document.getElementById('pa-status-field').hidden = !showPromo;
        regularError.hidden = !showRegular || !regularError.textContent;
        promoError.hidden = !showPromo || !promoError.textContent;
        const normalRows = showRegular ? regular.filter(r => kind === 'all' || kind === regularType(r)) : [];
        const totalPages = Math.max(1, Math.ceil(queue.length / perPage));
        current = Math.min(Math.max(1, page), totalPages);
        const fragment = document.createDocumentFragment();
        const counts = [];
        // 先渲染原来的姓名排序列表，再放推广提现。刷新用一次替换，不重复追加。
        if (showRegular && regularError.hidden) {
            const gifts = normalRows.filter(r => regularType(r) === 'gift').length;
            if (kind !== 'gift') counts.push('普通提现 ' + (normalRows.length - gifts) + ' 笔');
            if (kind !== 'normal') counts.push('礼物提现 ' + gifts + ' 笔');
            normalRows.forEach(r => fragment.append(regularCard(r)));
        }
        pages.replaceChildren();
        if (showPromo && promoError.hidden) {
            counts.push('推广提现 ' + queue.length + ' 笔');
            const group = document.createDocumentFragment();
            try {
                queue.slice((current - 1) * perPage, current * perPage).forEach(r => group.append(card(r)));
                fragment.append(group);
                if (totalPages > 1) pages.append(pager(current, totalPages, n => {
                    if (busy) return;
                    draw(n);
                    scrollToPromotion();
                }));
            } catch (err) {
                promoError.textContent = '推广记录显示失败。' + err.message;
                promoError.hidden = false;
            }
        }
        if (!fragment.childElementCount && regularError.hidden && promoError.hidden) {
            fragment.append(node('p', '暂无符合条件的提现记录', 'empty'));
        }
        list.replaceChildren(fragment);
        jump.hidden = !showPromo || !promoError.hidden || !normalRows.length || !queue.length;
        summary.textContent = counts.join('　·　');
    }

    function scrollToPromotion() {
        const first = list.querySelector('[data-type="promotion"]');
        if (first) first.scrollIntoView({block:'start'});
    }

    async function load(page) {
        lock(true);
        const selected = type.value;
        summary.textContent = '正在加载提现申请…';
        jump.hidden = true;
        regularError.hidden = promoError.hidden = true;
        regularError.textContent = promoError.textContent = '';
        try {
            const jobs = [];
            regular = [];
            queue = [];
            if (selected !== 'promotion') jobs.push(fetchRegular()
                .then(rows => { regular = rows; })
                .catch(e => { regularError.textContent = '普通及礼物提现加载失败。' + e.message; }));
            if (selected === 'all' || selected === 'promotion') jobs.push(
                request({action:'queue', status:filter.value})
                    .then(data => { queue = data.list; })
                    .catch(e => { promoError.textContent = '推广提现加载失败。' + e.message; }));
            await Promise.all(jobs);
            draw(page);
        } finally {
            lock(false);
        }
    }

    async function decide(row, action) {
        if (busy) return;
        const money = amount(row.actual_amount);
        const title = 'TG' + row.id + '　' + row.venue_id + ' / ' + row.venue_name + '　' + money + ' 元';
        const account = [row.account_name, row.account_type, row.bank_name, row.withdrawal_account]
            .filter(Boolean).join('　');
        let reason = '';
        if (action === 'approve') {
            if (!window.confirm(title + '\n' + account + '\n\n确认审核通过并转为待打款？此操作不会转账。')) return;
        } else if (action === 'reject') {
            const value = window.prompt(title + '\n仅可驳回尚未实际打款的申请。请输入驳回原因（1–200 字）。');
            if (value === null) return;
            reason = value.trim();
            if (!reason || Array.from(reason).length > 200) {
                window.alert('驳回原因须为 1–200 字，本次未提交。');
                return;
            }
            if (!window.confirm(title + '\n驳回原因　' + reason + '\n\n确认未打款并驳回？该笔金额将恢复可提现。')) return;
        } else if (action === 'pay') {
            if (!window.confirm(title + '\n' + account + '\n\n请核对收款人、账号和实际转账流水。已确认转账成功？')) return;
            if (!window.confirm('最终确认　' + title +
                '\n\n系统仅登记已打款，不会发起转账。确认后本次提取的推广收益将自动结算，操作不可撤回。')) return;
        } else return;

        lock(true);
        notify('正在提交 TG' + row.id + '…');
        try {
            await request(null, {action, id: Number(row.id), expected_status: row.status,
                expected_amount: money, reject_reason: reason});
            notify('TG' + row.id + ' ' + ({approve: '已审核通过，等待实际打款。', reject: '已驳回，金额已释放。',
                pay: '已登记打款并结算本次推广收益。'})[action]);
        } catch (e) {
            const warning = action === 'pay' ? '请刷新核实该笔状态和银行流水，切勿重复付款。' : '请核实最新状态。';
            notify('TG' + row.id + ' 操作未确认。' + e.message + ' ' + warning, true);
            window.alert(result.textContent);
        }
        await load(current);
        result.scrollIntoView({block: 'nearest'});
    }

    async function exportApproved() {
        if (busy) return;
        lock(true);
        try {
            if (!window.XLSX) throw new Error('Excel 组件载入失败，请刷新重试。');
            const rows = (await request({action: 'queue', status: 'approved'})).list
                .filter(row => row.status === 'approved');
            if (!rows.length) {
                notify('暂无已通过审核、等待打款的推广申请。');
                return;
            }
            const records = rows.map(row => ({
                '推广提现编号': 'TG' + row.id, '状态': '待打款', '场地ID': row.venue_id,
                '场地名称': String(row.venue_name), '账户姓名': String(row.account_name),
                '收款类型': String(row.account_type), '开户行': String(row.bank_name || ''),
                '申请时收款账号': String(row.withdrawal_account), '应到账金额（元）': Number(amount(row.actual_amount)),
                '账期开始': row.start_date, '账期结束': row.end_date, '关联订单数': Number(row.order_count),
                '申请时间': row.created_at, '审核时间': row.reviewed_at, '审核人': String(row.reviewer_name || ''),
                '备注': remark(row)
            }));
            const sheet = XLSX.utils.json_to_sheet(records);
            sheet['!cols'] = [18, 12, 10, 24, 18, 16, 24, 32, 20, 16, 16, 14, 23, 23, 18, 24].map(wch => ({wch}));
            records.forEach((item, i) => { sheet['I' + (i + 2)].z = '0.00'; });
            const book = XLSX.utils.book_new();
            XLSX.utils.book_append_sheet(book, sheet, '推广待打款');
            XLSX.writeFile(book, '推广待打款_' + new Date().toISOString().replace(/[:.-]/g, '') + '.xlsx');
            notify('已导出 ' + rows.length + ' 笔推广待打款申请。打款前请核对最新状态和流水，避免重复付款。');
        } catch (e) {
            notify('导出失败。' + e.message, true);
        } finally {
            lock(false);
        }
    }


    // 原有 Excel 读取普通及礼物的独立数据源，保留原字段和合计。
    async function exportRegular() {
        if (busy) return;
        lock(true);
        try {
            if (!window.XLSX) throw new Error('Excel 组件载入失败，请刷新重试。');
            const records = await fetchRegular();
            if (!records.length) {
                notify('暂无普通及礼物提现记录，无法导出。');
                return;
            }
            // 计算"实际打款"的总计值
            const totalActualAmount = records.reduce((sum, record) => sum + parseFloat(record.actual_amount), 0).toFixed(2);

            const wsData = records.map(record => ({
                '提现编号': record.id,  
                '账户姓名': record.account_name,  
                '场地名称': formatVenueName(record),  
                '账户类型': record.account_type,  
                '实际打款': `${record.actual_amount}`, 
                '提现账号': record.withdrawal_account,  
                '提现金额': `${record.withdrawal_amount}`, 
                '技术服务费': `${record.technical_service_fee}`, 
                '提现手续费': `${record.withdrawal_fee}`, 
                '申请时间': record.application_time,  
                '申请状态': record.application_status == 0 ? '待处理' : (record.application_status == 1 ? '已处理' : (record.application_status == 2 ? '已打款' : '拒绝')),
                '打款状态': record.payout_status == 0 ? '未打款' : '已打款'
            }));

            // 添加"实际打款"总计行
            wsData.push({
                '提现编号': '',
                '账户姓名': '',
                '场地名称': '',
                '账户类型': '',
                '实际打款': `${totalActualAmount}`,
                '提现账号': '',
                '提现金额': '',
                '技术服务费': '',
                '提现手续费': '',
                '申请时间': '',
                '申请状态': '',
                '打款状态': ''
            });

            const ws = XLSX.utils.json_to_sheet(wsData);
            const wb = XLSX.utils.book_new();  
            XLSX.utils.book_append_sheet(wb, ws, '提现记录');

            // 获取当前时间戳
            const timestamp = new Date().toISOString().replace(/[:.-]/g, '');

            // 生成带有时间戳的文件名
            const fileName = `提现记录_${timestamp}.xlsx`;

            XLSX.writeFile(wb, fileName);

        } catch (e) {
            notify('普通及礼物提现导出失败。' + e.message, true);
        } finally {
            lock(false);
        }
    }

    type.addEventListener('change', () => {
        filter.value = 'open';
        notify('');
        load(1);
    });
    filter.addEventListener('change', () => {
        // 历史推广状态单独查，避免已打款或驳回单混入其他类型的未打款队列。
        if (filter.value !== 'open') type.value = 'promotion';
        notify('');
        load(1);
    });
    jump.addEventListener('click', scrollToPromotion);
    refresh.addEventListener('click', () => { notify(''); load(current); });
    excel.addEventListener('click', exportApproved);
    regularExcel.addEventListener('click', exportRegular);
    load(1);
    setupThreshold();
})();
