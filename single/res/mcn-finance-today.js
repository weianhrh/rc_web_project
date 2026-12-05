'use strict';
(() => {
    const $=id=>document.getElementById(id);
    const escape=value=>String(value??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    const money=value=>Number(value).toLocaleString('zh-CN',{minimumFractionDigits:2,maximumFractionDigits:2});
    let orgId=null, summary=null, orderVenue=null, page=1, pages=1, summaryTicket=0, orderTicket=0, summaryAbort=null, orderAbort=null;
    function notice(text,error=false){$('todayNotice').textContent=text;$('todayNotice').className=error?'error':'';}
    function hideOrders(){orderTicket++;if(orderAbort)orderAbort.abort();orderVenue=null;$('todayOrdersPanel').hidden=true;$('todayOrders').replaceChildren();}
    async function request(params,signal){
        const response=await fetch('/api/index/MCNFinanceToday.php?'+new URLSearchParams({...params,_:Date.now()}),{credentials:'same-origin',cache:'no-store',signal});
        if(!response.ok)throw new Error('今日流水请求失败');
        const result=await response.json();if(result.code!==0)throw new Error(result.msg||'今日流水数据异常');return result.data;
    }
    function renderVenues(){
        if(!summary)return;
        const term=$('todaySearch').value.trim().toLowerCase();
        const rows=summary.venues.filter(v=>(!$('todayOnlyActive').checked||v.orders>0)&&(!term||`${v.venue_id} ${v.venue_name} ${v.anchors.map(a=>`${a.uid} ${a.nickname}`).join(' ')}`.toLowerCase().includes(term))).sort((a,b)=>Number(b.gross)-Number(a.gross)||a.venue_id-b.venue_id);
        $('todayCount').textContent=`${rows.length} / ${summary.venues.length} 个场地`;
        $('todayVenues').innerHTML=rows.map(v=>`<tr><td>${escape(v.venue_name)}<small>ID ${v.venue_id} · ${escape(v.level)}级</small><small>${v.anchors.length?'当前主播：'+v.anchors.map(a=>escape(a.nickname||'UID '+a.uid)).join('、'):'暂无绑定主播'}</small></td><td>${money(v.gross)}</td><td>${v.orders}</td><td>${v.payers}</td><td>${money(v.average_order)}</td><td>${money(v.promotion_deduction)}</td><td>${money(v.after_promotion)}</td><td>${money(v.estimated_net)}</td><td><button data-today-venue="${v.venue_id}"><i class="fas fa-list-ul" aria-hidden="true"></i> 订单明细</button></td></tr>`).join('')||'<tr><td colspan="9" class="empty">暂无匹配场地</td></tr>';
    }
    async function loadSummary(){
        if(summaryAbort)summaryAbort.abort();summaryAbort=new AbortController();const ticket=++summaryTicket;
        summary=null;hideOrders();$('todayStats').replaceChildren();$('todayVenues').replaceChildren();$('todayCount').textContent='';$('todayRefresh').disabled=true;notice('正在读取今天已完成的驾驶订单...');
        try{
            const data=await request({mcn_id:orgId},summaryAbort.signal);if(ticket!==summaryTicket)return;
            if(!Array.isArray(data.venues)||!data.totals)throw new Error('今日流水数据异常');
            summary=data;$('todayTitle').textContent=data.organization.mcn_name+' · 今日场地流水';
            $('todayScope').textContent=`${data.date} · 当前绑定场地 · 截至 ${data.as_of}（北京时间）`;
            $('todayStats').innerHTML=[['gross','今日真实驾驶消费'],['orders','已完成订单'],['payers','付费用户（机构去重）'],['estimated_net','今日预计到账']].map(([key,label])=>`<div><span>${label}</span><strong>${key==='orders'||key==='payers'?Number(data.totals[key]):money(data.totals[key])}</strong></div>`).join('');
            notice('已完成真实驾驶消费 · 排除能量、礼物 · 预计到账按各场地当前等级扣技术服务费及2%提现手续费，未含图传等其他扣减');renderVenues();
        }catch(error){if(ticket===summaryTicket&&error.name!=='AbortError'){summary=null;$('todayVenues').innerHTML='<tr><td colspan="9" class="empty">今日流水未加载</td></tr>';notice(error.message,true);}}
        finally{if(ticket===summaryTicket)$('todayRefresh').disabled=false;}
    }
    async function loadOrders(venueId,targetPage){
        if(orderAbort)orderAbort.abort();orderAbort=new AbortController();const ticket=++orderTicket;
        orderVenue=venueId;$('todayOrdersPanel').hidden=false;$('todayOrders').replaceChildren();$('todayOrderNotice').textContent='正在读取订单...';$('todayPager').textContent='';$('todayPrev').disabled=true;$('todayNext').disabled=true;
        const venue=summary?.venues.find(v=>v.venue_id===venueId);$('todayOrdersTitle').textContent=(venue?.venue_name||'场地')+' · 今日订单明细';
        try{
            const data=await request({mcn_id:orgId,venue_id:venueId,page:targetPage},orderAbort.signal);if(ticket!==orderTicket)return;
            if(!Array.isArray(data.orders))throw new Error('订单明细数据异常');
            page=data.page;pages=data.pages;
            $('todayOrderNotice').textContent=`${data.date} · 共 ${data.total} 笔 · 明细截至 ${data.as_of}`;
            $('todayOrders').innerHTML=data.orders.map(o=>`<tr><td>${escape(o.order_id)}</td><td>${escape(o.uid)}</td><td>${escape(o.serial_number)}</td><td>${escape(o.end_time?.slice(11))}</td><td>${escape(o.pays_type)}</td><td>${money(o.payment_amount)}</td><td>${money(o.promotion_deduction)}</td><td>${money(o.after_promotion)}</td></tr>`).join('')||'<tr><td colspan="8" class="empty">今天暂无有效消费订单</td></tr>';
            $('todayPager').textContent=`${page} / ${pages} 页`;$('todayPrev').disabled=page<=1;$('todayNext').disabled=page>=pages;
        }catch(error){if(ticket===orderTicket&&error.name!=='AbortError')$('todayOrderNotice').textContent=error.message;}
    }
    document.addEventListener('click',event=>{
        const button=event.target.closest('button[data-today]');if(!button)return;
        orgId=Number(button.dataset.today);$('todayTitle').textContent='MCN今日场地流水';$('todayScope').textContent='当前绑定场地 · 北京时间';$('todaySearch').value='';$('todayOnlyActive').checked=false;
        $('today').showModal();loadSummary();
    });
    $('todayVenues').addEventListener('click',event=>{const button=event.target.closest('[data-today-venue]');if(button){loadOrders(Number(button.dataset.todayVenue),1);$('todayOrdersPanel').scrollIntoView({behavior:'smooth',block:'start'});}});
    $('todayPrev').addEventListener('click',()=>{if(orderVenue!==null&&page>1)loadOrders(orderVenue,page-1);});
    $('todayNext').addEventListener('click',()=>{if(orderVenue!==null&&page<pages)loadOrders(orderVenue,page+1);});
    $('todaySearch').addEventListener('input',renderVenues);$('todayOnlyActive').addEventListener('change',renderVenues);
    $('todayRefresh').addEventListener('click',loadSummary);$('todayOrderClose').addEventListener('click',hideOrders);
    $('todayClose').addEventListener('click',()=>$('today').close());
    $('today').addEventListener('close',()=>{summaryTicket++;if(summaryAbort)summaryAbort.abort();hideOrders();summary=null;$('todayStats').replaceChildren();$('todayVenues').replaceChildren();});
})();
