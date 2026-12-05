'use strict';
(() => {
    const $=id=>document.getElementById(id);
    const definitions=[['bill_amount','每日账单','#1677ff'],['bill_net','账单预计到账','#19826b'],['unchecked','当前未核对（按账期）','#d49a23'],['withdrawal_requested','提现申请（应付）','#8967ad'],['paid','已打款（有日期）','#e36d56']];
    let orgId=null, data=null, chart=null, controller=null, generation=0, library=null;
    const money=v=>v===null?'未出账':Number(v).toLocaleString('zh-CN',{minimumFractionDigits:2,maximumFractionDigits:2});
    function dateAt(offset){const day=new Date(Date.now()+8*3600000);day.setUTCHours(0,0,0,0);day.setUTCDate(day.getUTCDate()+offset);return day.toISOString().slice(0,10);}
    function range(days){$('trendEnd').value=dateAt(-1);const end=new Date($('trendEnd').value+'T00:00:00Z');end.setUTCDate(end.getUTCDate()-days+1);$('trendStart').value=end.toISOString().slice(0,10);}
    function notice(message,error=false){$('trendNotice').textContent=message;$('trendNotice').className=error?'error':'';}
    function clear(){data=null;if(chart)chart.clear();$('trendStats').replaceChildren();$('trendRows').replaceChildren();$('trendExport').disabled=true;$('trendNoData').hidden=true;}
    function loadLibrary(){
        if(library)return library;
        library=new Promise((resolve,reject)=>{
            if(!window.layui){reject(new Error('图表组件加载失败'));return;}
            const timer=setTimeout(()=>reject(new Error('图表组件加载超时')),10000);
            layui.config({base:'/res/modules/'}).extend({echarts:'echarts',echartsTheme:'echartsTheme'});
            layui.use(['echarts'],()=>{clearTimeout(timer);resolve(layui.echarts);});
        }).catch(error=>{library=null;throw error;});
        return library;
    }
    async function renderChart(ticket){
        try{
            const echarts=await loadLibrary();
            if(ticket!==generation||!data||!$('trend').open)return;
            const selected=definitions.filter(([key])=>$('series-'+key).checked);
            if(!chart)chart=echarts.init($('trendChart'));else chart.resize();
            chart.setOption({animation:false,color:selected.map(d=>d[2]),grid:{x:widthSmall()?52:76,y:24,x2:20,y2:70},tooltip:{trigger:'axis'},legend:{show:false,data:selected.map(d=>d[1]),selected:{}},xAxis:[{type:'category',boundaryGap:false,data:data.days.map(d=>d.date.slice(5)),axisLabel:{rotate:widthSmall()?45:0,interval:'auto'}}],yAxis:[{type:'value',name:'元',axisLabel:{formatter:v=>Math.abs(v)>=10000?(v/10000).toFixed(1)+'万':v}}],series:selected.map(([key,label,color])=>({name:label,type:'line',data:data.days.map(d=>d[key]===null?'-':Number(d[key])),symbol:'emptyCircle',symbolSize:3,itemStyle:{normal:{color,lineStyle:{width:2}}}}))},true);
        }catch(error){if(ticket===generation)notice(error.message+'；每日明细仍可查看',true);}
    }
    function widthSmall(){return window.innerWidth<600;}
    function render(){
        const fields=[['bill_amount','区间账单金额'],['bill_net','账单预计到账'],['unchecked','当前未核对金额'],['withdrawal_requested','提现申请应付金额']];
        $('trendStats').innerHTML=fields.map(([key,label])=>`<div><span>${label}</span><strong>${money(data.totals[key])}</strong></div>`).join('');
        $('trendRows').innerHTML=data.days.slice().reverse().map(d=>`<tr><td>${d.date}</td>${definitions.map(([key])=>`<td>${money(d[key])}</td>`).join('')}</tr>`).join('');
        $('trendScope').textContent='当前绑定 '+data.venue_count+' 个场地 · 账单按账期，提现按申请日，打款按记录日期 · 单位：元';
        const missing=data.undated_paid_count?`所选申请期内，${data.undated_paid_count}笔已打款记录缺少打款日期，共${money(data.undated_paid_amount)}元，未计入打款曲线。`:'';
        notice('截至 '+data.as_of+' · '+data.bill_days+'/'+data.days.length+' 天已有账单。'+missing);
        $('trendNoData').hidden=data.days.some(d=>d.bill_count>0||d.application_count>0||d.payout_count>0);
        $('trendExport').disabled=false;
        renderChart(generation);
    }
    async function load(){
        if(orgId===null)return;
        if(controller)controller.abort();controller=new AbortController();const ticket=++generation;
        clear();$('trendLoad').disabled=true;notice('正在加载流水数据...');
        const start=$('trendStart').value,end=$('trendEnd').value;
        try{
            const days=(Date.parse(end)-Date.parse(start))/86400000+1;
            if(!start||!end||!Number.isFinite(days)||days<1||days>180||end>dateAt(0))throw new Error('请选择不晚于今天的1至180天日期范围');
            const params=new URLSearchParams({mcn_id:String(orgId),start,end,_:String(Date.now())});
            const response=await fetch('/api/index/MCNFinanceTrend.php?'+params,{credentials:'same-origin',cache:'no-store',signal:controller.signal});
            if(!response.ok)throw new Error('流水数据请求失败');
            const result=await response.json();
            if(ticket!==generation)return;
            if(result.code!==0||!Array.isArray(result.data?.days))throw new Error(result.msg||'流水数据异常');
            data=result.data;$('trendTitle').textContent=data.organization.mcn_name+' · 每日流水趋势';render();
        }catch(error){if(ticket===generation&&error.name!=='AbortError'){clear();notice(error.message,true);}}
        finally{if(ticket===generation)$('trendLoad').disabled=false;}
    }
    $('trendStart').max=dateAt(0);$('trendEnd').max=dateAt(0);
    $('trendLegend').innerHTML=definitions.map(([key,label,color],i)=>`<label style="--series-color:${color}"><input id="series-${key}" type="checkbox" ${i<2?'checked':''}><i aria-hidden="true"></i>${label}</label>`).join('');
    document.addEventListener('click',event=>{
        const button=event.target.closest('button[data-trend]');if(!button)return;
        orgId=Number(button.dataset.trend);$('trendTitle').textContent='MCN每日流水趋势';$('trendScope').textContent='当前绑定场地 · 单位：元';
        $('trendPreset').value='30';range(30);$('trend').showModal();load();
    });
    $('trendClose').addEventListener('click',()=>$('trend').close());
    $('trend').addEventListener('close',()=>{generation++;if(controller)controller.abort();clear();});
    $('trendPreset').addEventListener('change',()=>{if($('trendPreset').value!=='custom'){range(Number($('trendPreset').value));load();}});
    for(const id of ['trendStart','trendEnd'])$(id).addEventListener('change',()=>{$('trendPreset').value='custom';});
    $('trendForm').addEventListener('submit',event=>{event.preventDefault();load();});
    $('trendLegend').addEventListener('change',()=>{if(data)renderChart(generation);});
    window.addEventListener('resize',()=>{if(chart&&data)renderChart(generation);});
    $('trendExport').addEventListener('click',()=>{
        if(!data)return;
        const csv=['日期,每日账单金额,账单预计到账,当前未核对金额,提现申请应付金额,已打款金额（有日期）',...data.days.map(d=>[d.date,...definitions.map(([key])=>d[key]??'未出账')].join(','))].join('\r\n');
        const url=URL.createObjectURL(new Blob(['\uFEFF'+csv],{type:'text/csv;charset=utf-8'}));const link=document.createElement('a');link.href=url;link.download=`MCN_${orgId}_${data.start}_${data.end}.csv`;link.click();setTimeout(()=>URL.revokeObjectURL(url),1000);
    });
})();
