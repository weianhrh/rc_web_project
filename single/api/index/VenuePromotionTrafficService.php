<?php
function promotionTrafficQuery($db,$sql,$params=[],$write=false) {
    $rows=$db->query($sql,$params,$write);
    if ($rows===false) throw new RuntimeException('Promotion traffic query failed');
    return $rows;
}
function promotionTrafficContext($db,$token,$cookies,$lock=false) {
    $suffix=$lock?' FOR UPDATE':'';
    $rows=promotionTrafficQuery($db,'SELECT id,role_id,venue_id,account_type,mcn_id FROM admin_users WHERE session_token=? LIMIT 1'.$suffix,[$token]);
    $actor=$rows[0]??null;
    if (!$actor || !in_array((int)$actor['role_id'],[1,2,3,4],true)) throw new RuntimeException('请先登录',1001);
    $isMcn=($actor['account_type']??'single')==='mcn' && (int)$actor['mcn_id']>0;
    $venueId=(int)$actor['venue_id'];
    if ($isMcn) {
        $org=promotionTrafficQuery($db,'SELECT id FROM mcn_organizations WHERE id=? AND status=1'.$suffix,[(int)$actor['mcn_id']]);
        if (!$org) throw new RuntimeException('MCN机构不存在或已停用',403);
        $members=promotionTrafficQuery($db,'SELECT venue_id FROM mcn_venues WHERE mcn_id=? AND status=1 ORDER BY venue_id'.$suffix,[(int)$actor['mcn_id']]);
        $ids=array_map(function($r){return (int)$r['venue_id'];},$members);
        $scope=$cookies['venue_scope']??'all';
        if (!is_string($scope)) throw new RuntimeException('场地范围无效',400);
        if (count($ids)>1 && $scope==='all') throw new RuntimeException('请先切换到具体场地',403);
        if (isset($cookies['selected_venue_id'])) {
            $selected=$cookies['selected_venue_id'];
            if (!is_string($selected) || !preg_match('/^[1-9]\d{0,8}$/D',$selected)) throw new RuntimeException('当前场地无效，请刷新工作台',403);
            $venueId=(int)$selected;
        }
        if (!in_array($venueId,$ids,true)) throw new RuntimeException('无权管理当前场地',403);
    }
    if ($venueId<=0) throw new RuntimeException('账号未绑定场地',403);
    $venues=promotionTrafficQuery($db,'SELECT id,venue_name FROM venues WHERE id=?'.$suffix,[$venueId]);
    if (!$venues) throw new RuntimeException('场地不存在',404);
    return ['venue_id'=>$venueId,'venue_name'=>$venues[0]['venue_name'],'operator_admin_id'=>(int)$actor['id'],'can_edit'=>in_array((int)$actor['role_id'],[1,2,3],true)];
}
function promotionTrafficState($db,$context,$lock=false) {
    $rows=promotionTrafficQuery($db,'SELECT enabled,revision,updated_at,updated_by_admin_id FROM venue_promotion_traffic_settings WHERE venue_id=?'.($lock?' FOR UPDATE':''),[$context['venue_id']]);
    $row=$rows[0]??null;
    return ['venue_id'=>$context['venue_id'],'venue_name'=>$context['venue_name'],'enabled'=>$row?(int)$row['enabled']===1:true,'revision'=>$row?(int)$row['revision']:0,'updated_at'=>$row['updated_at']??null,'updated_by_admin_id'=>isset($row['updated_by_admin_id'])?(int)$row['updated_by_admin_id']:null,'can_edit'=>$context['can_edit'],'stored'=>$row!==null];
}
function promotionTrafficSave($db,$context,$input) {
    if (!$context['can_edit']) throw new RuntimeException('仅场地管理账号可修改',403);
    if ($input['venue_id']!==$context['venue_id']) throw new RuntimeException('当前管理场地已变更，请刷新工作台',403);
    $state=promotionTrafficState($db,$context,true);
    if ($state['revision']!==$input['expected_revision']) throw new RuntimeException('设置已被其他页面修改，已为您重新读取',409);
    if ($state['enabled']!==$input['enabled'] || !$state['stored']) {
        if ($state['stored']) {
            $affected=promotionTrafficQuery($db,'UPDATE venue_promotion_traffic_settings SET enabled=?,revision=revision+1,updated_by_admin_id=?,updated_at=NOW() WHERE venue_id=? AND revision=?',[(int)$input['enabled'],$context['operator_admin_id'],$context['venue_id'],$state['revision']],true);
        } else {
            $affected=promotionTrafficQuery($db,'INSERT INTO venue_promotion_traffic_settings (venue_id,enabled,revision,updated_by_admin_id) VALUES (?,?,1,?)',[$context['venue_id'],(int)$input['enabled'],$context['operator_admin_id']],true);
        }
        if ($affected!==1) throw new RuntimeException('Setting write failed');
    }
    return promotionTrafficState($db,$context,true);
}
