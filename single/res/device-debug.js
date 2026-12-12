'use strict';
(() => {
    const $=id=>document.getElementById(id),api='/api/devMgr/device_command.php';
    const serial=new URLSearchParams(location.search).get('serial_number')||'';
    let metadata=null,lease='',csrf='',working=false,pulseTask=null,ending=false,paused=false,heartbeat=null,loading=false,activeHold=null;
    const escape=v=>String(v??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    function notice(text,error=false){$('notice').textContent=text;$('notice').className=error?'error':'';}
    function log(text,error=false){const row=document.createElement('div');row.textContent='['+new Date().toLocaleTimeString('zh-CN',{hour12:false})+'] '+text;row.className=error?'error':'';$('log').appendChild(row);while($('log').children.length>100)$('log').firstChild.remove();$('log').scrollTop=$('log').scrollHeight;}
    function controls(){
        const expired=metadata?.session?.expired;
        $('begin').disabled=working||ending||loading||!!lease||!metadata?.can_begin||!$('safety').checked;
        $('stop').disabled=!lease||ending;$('finish').disabled=!lease||ending;
        $('refresh').disabled=working||ending||loading;$('duration').disabled=working||ending;
        document.querySelectorAll('[data-action]').forEach(b=>{const held=activeHold?.key===b.dataset.action&&!activeHold.released;b.disabled=!lease||(working&&!held)||ending||paused||expired||!!metadata?.blocked_reason||!metadata?.profile;b.setAttribute('aria-pressed',held?'true':'false');});
        $('sessionState').textContent=ending?'正在停止并结束调试':lease?(expired?'会话已过期，设备保持未共享':paused?'调试已暂停，设备保持未共享':'调试中 · 设备未共享'):'未开始调试';
    }
    async function readJson(response){let result;try{result=await response.json();}catch(e){throw new Error('服务器响应异常，设备状态未确认');}if(!response.ok||Number(result.code)!==200)throw new Error(result.msg||'调试操作未确认');return result.data;}
    function payload(action,extra={}){return new URLSearchParams({command_type:'device_debug',serial_number:serial,action,csrf_token:csrf,lock_token:lease,...extra});}
    async function post(action,extra={},keepalive=false){return readJson(await fetch(api,{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/x-www-form-urlencoded;charset=UTF-8'},body:payload(action,extra),keepalive}));}
    function startHeartbeat(){if(heartbeat)clearInterval(heartbeat);heartbeat=null;if(!lease||metadata?.session?.expired)return;heartbeat=setInterval(async()=>{try{await post('heartbeat');}catch(error){clearInterval(heartbeat);heartbeat=null;paused=true;controls();notice(error.message+'；设备保持未共享，请结束调试后重试',true);try{await post('stop');}catch(e){log(e.message,true);}}},20000);}
    function renderActions(){
        $('controls').dataset.type=String(metadata?.profile?.type||'');
        if(!metadata?.profile){$('controls').innerHTML='<div class="empty">此车型暂不提供动作测试</div>';return;}
        const labels={vehicle:'行驶与转向',accessories:'旋转与发射 · 按住测试，最多2秒',dx:'大臂',xs:'小臂',ws:'铲斗',lz:'回转',ql:'左履带',qr:'右履带'},groups={};
        for(const [key,action]of Object.entries(metadata.profile.actions))(groups[action.group]??=[]).push([key,action]);
        const icons={rotate_left:'fa-undo',rotate_right:'fa-redo',fire:'fa-crosshairs'};
        $('controls').innerHTML=Object.entries(groups).map(([group,actions])=>`<div class="action-group" data-group="${escape(group)}"><h3>${escape(labels[group]||group)}</h3><div class="action-pair">${actions.map(([key,action],i)=>`<button type="button" data-action="${escape(key)}" data-interaction="${action.interaction==='hold'?'hold':'pulse'}" disabled><i class="fas ${icons[key]||(i%2?'fa-arrow-down':'fa-arrow-up')}" aria-hidden="true"></i>${escape(action.label)}<small>${escape(action.commands.join(' '))}${action.interaction==='hold'?'<br>松开 '+escape(action.stops.join(' ')):''}</small></button>`).join('')}</div></div>`).join('');
    }
    async function load(){
        if(loading||working||ending)return;loading=true;controls();
        try{metadata=await readJson(await fetch(api+'?'+new URLSearchParams({view:'device_debug',serial_number:serial,_:Date.now()}),{credentials:'same-origin',cache:'no-store'}));csrf=metadata.csrf_token;lease=metadata.session?.lock_token||'';paused=false;
            const d=metadata.device;$('deviceName').textContent=d.name||'';$('serial').textContent=d.serial_number;$('venue').textContent=(d.venue_name||'未绑定')+'（'+d.venue_id+'）';$('type').textContent=(metadata.profile?.label||'未支持车型')+' · 类型 '+(d.car_type??'未配置');$('room').textContent=d.room_id||'未绑定';$('online').textContent=d.status||'未知';$('sharing').textContent=d.sharing_status||'未知';$('expires').textContent=metadata.session?'会话有效期至 '+metadata.session.expires_at:'';renderActions();
            notice(metadata.blocked_reason||(metadata.session?.expired?'调试会话已过期，请先结束调试':lease?'调试会话已恢复，设备保持未共享':'设备信息已读取，尚未发送动作指令'),!!metadata.blocked_reason);startHeartbeat();
        }catch(error){metadata=null;paused=true;notice(error.message,true);log(error.message,true);}
        finally{loading=false;controls();}
    }
    async function stop(){if(!lease)return;if(activeHold)releaseHold();paused=true;controls();try{const data=await post('stop');notice(data.message);log(data.message);}catch(error){notice(error.message,true);log(error.message,true);}}
    async function finish(){
        if(!lease||ending)return !lease;ending=true;controls();
        try{if(activeHold&&!(await releaseHold()))throw new Error('松开关闭指令未确认');if(pulseTask){await post('stop');await pulseTask;}const data=await post('finish');log(data.message);lease='';if(heartbeat)clearInterval(heartbeat);heartbeat=null;ending=false;await load();return true;}
        catch(error){paused=true;notice(error.message+'；未自动恢复共享，请现场核实',true);log(error.message,true);return false;}
        finally{ending=false;controls();}
    }
    $('begin').addEventListener('click',async()=>{if($('begin').disabled)return;working=true;controls();try{const data=await post('begin');lease=data.lock_token;log(data.message);}catch(error){notice(error.message,true);log(error.message,true);}finally{working=false;await load();}});
    function beginHold(button,source,pointerId=null){
        if(button.disabled||working||activeHold||ending)return;
        const key=button.dataset.action,action=metadata?.profile?.actions[key];if(action?.interaction!=='hold')return;
        const bytes=new Uint8Array(16);crypto.getRandomValues(bytes);
        const hold={key,source,pointerId,pressId:Array.from(bytes,b=>b.toString(16).padStart(2,'0')).join(''),released:false,motionTask:null,releasePromise:null,timer:null};
        activeHold=hold;working=true;controls();log(action.label+' · 按下');
        hold.motionTask=(async()=>{try{const data=await post('hold',{action_key:key,press_id:hold.pressId});notice(data.message);log(data.message);}catch(error){paused=true;notice(error.message+'；设备保持未共享',true);log(error.message,true);}finally{if(!hold.released)releaseHold();}})();
        pulseTask=hold.motionTask;hold.timer=setTimeout(()=>releaseHold(),2000);
    }
    function releaseHold(){
        const hold=activeHold;if(!hold)return Promise.resolve(true);if(hold.releasePromise)return hold.releasePromise;
        hold.released=true;clearTimeout(hold.timer);
        hold.releasePromise=(async()=>{let failure='';try{const data=await post('release',{action_key:hold.key,press_id:hold.pressId},true);log(data.message);}catch(error){failure=error.message;paused=true;log(failure,true);}finally{await hold.motionTask;if(activeHold===hold){activeHold=null;working=false;pulseTask=null;if(failure)notice(failure+'；松开关闭结果未确认，设备保持未共享',true);controls();}}return !failure;})();
        controls();return hold.releasePromise;
    }
    $('controls').addEventListener('pointerdown',event=>{const b=event.target.closest('[data-interaction="hold"]');if(!b||event.button!==0||b.disabled)return;event.preventDefault();beginHold(b,'pointer',event.pointerId);if(activeHold?.pointerId===event.pointerId){try{b.setPointerCapture(event.pointerId);}catch(e){releaseHold();}}});
    $('controls').addEventListener('contextmenu',event=>{if(event.target.closest('[data-interaction="hold"]'))event.preventDefault();});
    for(const name of ['pointerup','pointercancel','lostpointercapture'])window.addEventListener(name,event=>{if(activeHold?.source==='pointer'&&activeHold.pointerId===event.pointerId)releaseHold();},true);
    $('controls').addEventListener('keydown',event=>{const b=event.target.closest('[data-interaction="hold"]');if(!b||![' ','Enter'].includes(event.key))return;event.preventDefault();if(!event.repeat)beginHold(b,'keyboard');});
    window.addEventListener('keyup',event=>{if(activeHold?.source==='keyboard'&&[' ','Enter'].includes(event.key)){event.preventDefault();releaseHold();}});
    window.addEventListener('blur',()=>{if(activeHold)releaseHold();});
    $('controls').addEventListener('click',event=>{const b=event.target.closest('[data-action]');if(!b||b.disabled||working||b.dataset.interaction==='hold')return;const key=b.dataset.action,action=metadata.profile.actions[key];working=true;controls();log(action.label+' · '+$('duration').value+' ms');pulseTask=(async()=>{try{const data=await post('pulse',{action_key:key,duration_ms:$('duration').value});log(data.message);notice(data.message);}catch(error){paused=true;notice(error.message+'；设备保持未共享',true);log(error.message,true);}finally{working=false;pulseTask=null;controls();}})();});
    $('stop').addEventListener('click',stop);$('finish').addEventListener('click',finish);$('refresh').addEventListener('click',load);$('safety').addEventListener('change',controls);$('clear').addEventListener('click',()=>$('log').replaceChildren());$('duration').addEventListener('input',()=>$('durationValue').textContent=$('duration').value+' ms');
    $('back').addEventListener('click',async event=>{if(!lease)return;event.preventDefault();if(await finish())location.href=$('back').href;});
    document.addEventListener('visibilitychange',()=>{if(document.hidden&&lease)stop();});
    window.addEventListener('pagehide',()=>{if(lease){if(activeHold)navigator.sendBeacon(api,payload('release',{action_key:activeHold.key,press_id:activeHold.pressId}));navigator.sendBeacon(api,payload('finish'));}});
    if(!serial){notice('缺少设备序列号，请从设备管理进入',true);controls();}else load();
})();
