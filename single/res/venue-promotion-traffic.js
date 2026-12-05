'use strict';
(() => {
    const wrap=document.getElementById('promotion-traffic-wrap'),toggle=document.getElementById('promotion-traffic-switch'),status=document.getElementById('promotion-traffic-status'),message=document.getElementById('promotion-traffic-message'),retry=document.getElementById('promotion-traffic-retry');
    let venueId=null,state=null,ticket=0,request=null,saving=false,confirming=false,confirmation=null,resolveConfirmation=null;
    function confirmChange(enabled){
        if(!confirmation){
            confirmation=document.createElement('dialog');
            confirmation.id='promotion-traffic-confirm';
            confirmation.setAttribute('aria-labelledby','promotion-traffic-confirm-title');
            confirmation.setAttribute('aria-describedby','promotion-traffic-confirm-copy');
            confirmation.innerHTML='<h2 id="promotion-traffic-confirm-title"></h2><p id="promotion-traffic-confirm-copy"></p><div class="promotion-traffic-confirm-actions"><button type="button" id="promotion-traffic-confirm-cancel"></button><button type="button" id="promotion-traffic-confirm-accept"></button></div>';
            document.body.appendChild(confirmation);
            document.getElementById('promotion-traffic-confirm-cancel').addEventListener('click',()=>confirmation.close('cancel'));
            document.getElementById('promotion-traffic-confirm-accept').addEventListener('click',()=>confirmation.close('confirm'));
            confirmation.addEventListener('close',()=>{const resolve=resolveConfirmation;resolveConfirmation=null;if(resolve)resolve(confirmation.returnValue==='confirm');});
        }
        document.getElementById('promotion-traffic-confirm-title').textContent=enabled?'确认开启推广流量？':'确认关闭推广流量？';
        document.getElementById('promotion-traffic-confirm-copy').textContent=enabled?'开启后，您的场地将参与推广流量分发，获得更多用户曝光机会。':'关闭后，您的场地将不再参与推广流量分发。';
        document.getElementById('promotion-traffic-confirm-cancel').textContent=enabled?'暂不开启':'暂不关闭';
        const accept=document.getElementById('promotion-traffic-confirm-accept');
        accept.textContent=enabled?'确认开启':'确认关闭';
        accept.classList.toggle('is-danger',!enabled);
        confirmation.returnValue='cancel';
        return new Promise((resolve,reject)=>{
            resolveConfirmation=resolve;
            try{confirmation.showModal();document.getElementById('promotion-traffic-confirm-cancel').focus({preventScroll:true});}
            catch(error){resolveConfirmation=null;reject(error);}
        });
    }
    function apply(data){
        state=data;toggle.checked=data.enabled;toggle.disabled=!data.can_edit;
        toggle.title=data.can_edit?'接受推广流量':'仅场地管理账号可修改';
        status.textContent=data.enabled?'已开启':'已关闭';retry.hidden=true;
    }
    async function read(showNotice=''){
        if(!venueId)return;
        if(request)request.abort();request=new AbortController();const current=++ticket;
        state=null;toggle.disabled=true;status.textContent='读取中';retry.hidden=true;message.textContent=showNotice;
        try{
            const response=await fetch('/api/index/VenuePromotionTraffic.php?venue_id='+venueId+'&_='+Date.now(),{credentials:'same-origin',cache:'no-store',signal:request.signal});
            if(!response.ok)throw new Error('状态读取失败，请重试');
            const result=await response.json();if(current!==ticket)return;
            if(result.code!==0||result.data?.venue_id!==venueId)throw new Error(result.msg||'场地状态不匹配，请刷新工作台');
            apply(result.data);
        }catch(error){if(current===ticket&&error.name!=='AbortError'){status.textContent='未读取';message.textContent=error.message;retry.hidden=false;}}
    }
    function context(detail){
        if(confirmation?.open)confirmation.close('cancel');
        ticket++;if(request)request.abort();state=null;toggle.disabled=true;
        venueId=detail?.read_only?null:Number(detail?.venue_id)||null;
        wrap.hidden=!venueId;message.textContent='';
        if(venueId)read();
    }
    toggle.addEventListener('change',async()=>{
        if(!state||!state.can_edit||saving||confirming)return;
        const next=toggle.checked,previous=state,currentVenue=venueId;toggle.checked=previous.enabled;
        confirming=true;
        let accepted=false;
        try{accepted=await confirmChange(next);}
        catch(error){message.textContent='确认弹窗打开失败，请刷新页面后重试';}
        finally{confirming=false;}
        if(!accepted||venueId!==currentVenue||state!==previous)return;
        toggle.disabled=true;saving=true;status.textContent='保存中';message.textContent='';
        try{
            const response=await fetch('/api/index/VenuePromotionTraffic.php',{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json','X-CSRF-Token':previous.csrf_token},body:JSON.stringify({venue_id:currentVenue,enabled:next,expected_revision:previous.revision})});
            if(!response.ok)throw new Error('保存结果未确认，已重新读取当前状态');
            const result=await response.json();
            if(venueId!==currentVenue)return;
            if(result.code!==0||result.data?.venue_id!==currentVenue)throw new Error(result.msg||'保存结果未确认，已重新读取当前状态');
            apply(result.data);
        }catch(error){if(venueId===currentVenue)await read(error.message||'保存结果未确认，已重新读取当前状态');}
        finally{saving=false;}
    });
    retry.addEventListener('click',()=>read());
    window.addEventListener('workspace-venue-ready',event=>context(event.detail));
    if(window.__venueId||window.__allVenueReadonly)context({venue_id:window.__venueId,read_only:window.__allVenueReadonly});
})();
