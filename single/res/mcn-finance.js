'use strict';
(() => {
    const $ = id => document.getElementById(id);
    let organizations = [], activeId = null, loading = false;
    const money = value => value === null ? '--' : Number(value).toLocaleString('zh-CN', {minimumFractionDigits:2,maximumFractionDigits:2});
    const escape = value => String(value ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    const fields = [['settled','累计已结算到账'],['unchecked','未核对账单金额'],['unchecked_net','未核对预计到账'],['available','可提现 · 扣费前'],['estimated_net','可提现预计到账'],['pending','已申请待打款']];
    function filtered() {
        const term = $('search').value.trim().toLowerCase(), status = $('status').value, sort = $('sort').value;
        return organizations.filter(o => (status === 'all' || String(o.status) === status) && (!term || (o.id+' '+o.mcn_name+' '+o.venues.map(v => v.venue_id+' '+v.venue_name).join(' ')).toLowerCase().includes(term)))
            .sort((a,b) => sort === 'id' ? a.id-b.id : Number(b[sort] ?? -1)-Number(a[sort] ?? -1) || a.id-b.id);
    }
    function render() {
        const rows = filtered();
        $('count').textContent = `${rows.length} 家机构`;
        $('metrics').innerHTML = fields.map(([key,label]) => {
            const value = rows.some(r => r[key] === null) ? null : (rows.reduce((s,r) => s+Math.round(Number(r[key])*100),0)/100).toFixed(2);
            return `<div class="metric"><span>${label}</span><strong>${money(value)}</strong></div>`;
        }).join('');
        $('rows').innerHTML = rows.map(o => `<tr><td><span class="org-name">${escape(o.mcn_name)}</span>${o.status!==1?'<span class="tag">停用</span>':''}<small>机构 ID ${o.id}</small></td><td>${o.venue_count}</td>${fields.map(([k])=>`<td>${money(o[k])}</td>`).join('')}<td><div class="trend-actions"><button data-id="${o.id}"><i class="fas fa-list-ul" aria-hidden="true"></i> 场地明细</button><button data-trend="${o.id}"><i class="fas fa-chart-line" aria-hidden="true"></i> 流水趋势</button><button data-today="${o.id}"><i class="fas fa-calendar-day" aria-hidden="true"></i> 今日流水</button></div></td></tr>`).join('') || '<tr><td colspan="9" class="empty">暂无匹配机构</td></tr>';
    }
    function detail(id) {
        const org = organizations.find(o => o.id === id);
        if (!org) return;
        activeId = id;
        $('detailTitle').textContent = org.mcn_name + ' · 场地资金明细';
        $('detailRows').innerHTML = org.venues.map(v => `<tr><td>${escape(v.venue_name)}<small>ID ${v.venue_id} · ${escape(v.level)}级</small></td>${['settled','unchecked','unchecked_net','balance','frozen','refund','locked','image_fee','available','estimated_net','gift_available','pending'].map(k=>`<td>${money(v[k])}</td>`).join('')}<td class="${v.has_funds?'':'disabled'}">${v.has_funds?'已绑定':'未绑定'}</td></tr>`).join('') || '<tr><td colspan="14" class="empty">暂无绑定场地</td></tr>';
        if (!$('detail').open) $('detail').showModal();
    }
    async function load() {
        if (loading) return;
        loading = true; $('refresh').disabled = true;
        $('notice').className = ''; $('notice').textContent = '正在加载财务数据...';
        try {
            const response = await fetch('/api/index/MCNFinanceSummary.php?_='+Date.now(), {credentials:'same-origin',cache:'no-store'});
            if (!response.ok) throw new Error('财务数据请求失败');
            const result = await response.json();
            if (result.code !== 0 || !Array.isArray(result.data?.organizations)) throw new Error(result.msg || '财务数据异常');
            organizations = result.data.organizations;
            $('asof').textContent = '当前绑定场地累计 · 单位：元 · 截至 '+result.data.as_of+'（北京时间）';
            $('notice').textContent = result.data.warning || '';
            $('notice').className = result.data.warning ? 'error' : '';
            render();
            if ($('detail').open && activeId !== null) detail(activeId);
        } catch(error) {
            organizations = []; render();
            $('metrics').innerHTML = '';
            $('rows').innerHTML = '<tr><td colspan="9" class="empty">财务数据未加载</td></tr>';
            $('asof').textContent = '当前绑定场地累计 · 金额单位：元 · 北京时间';
            $('notice').textContent = error.message; $('notice').className = 'error';
            if ($('detail').open) $('detail').close();
        } finally { loading = false; $('refresh').disabled = false; }
    }
    $('rows').addEventListener('click', e => { const button = e.target.closest('button[data-id]'); if (button) detail(Number(button.dataset.id)); });
    $('close').addEventListener('click', () => $('detail').close());
    $('refresh').addEventListener('click', load);
    $('search').addEventListener('input',render);
    $('status').addEventListener('change',render);
    $('sort').addEventListener('change',render);
    load();
})();
