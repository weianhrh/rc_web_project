<?php
function deviceDebugProfile(array $v): ?array {
    $type=(int)($v['car_type']??0);
    if ($type===3) {
        $labels=['dx'=>['大臂上升','大臂下降'],'xs'=>['小臂伸出','小臂收回'],'ws'=>['铲斗收斗','铲斗放斗'],'lz'=>['上车体左转','上车体右转'],'ql'=>['左履带前进','左履带后退'],'qr'=>['右履带前进','右履带后退']];
        $actions=[];$stops=[];
        foreach ($labels as $channel=>$names) {foreach($names as $i=>$name)$actions[$channel.($i+1)]=['label'=>$name,'group'=>$channel,'commands'=>['+'.$channel.'#'.($i+1).'-'],'stops'=>['+'.$channel.'#0-']];$stops[]='+'.$channel.'#0-';}
        return ['type'=>3,'label'=>'挖机','actions'=>$actions,'stops'=>$stops];
    }
    if ($type!==1) return null;
    $settings=[];
    foreach (['throttle','direction'] as $key) {
        foreach (['min','mid','max'] as $part) { $value=$v[$key.'_'.$part]??null;if(!is_numeric($value)||(int)$value<1000||(int)$value>2000)return null;$settings[$key.'_'.$part]=(int)$value; }
        if (!($settings[$key.'_min']<$settings[$key.'_mid']&&$settings[$key.'_mid']<$settings[$key.'_max'])) return null;
    }
    $toward=function($key,$end)use($settings){return (int)round($settings[$key.'_mid']+($settings[$key.'_'.$end]-$settings[$key.'_mid'])*0.25);};
    $stops=['+sp#'.$settings['throttle_mid'].'-','+md#'.$settings['direction_mid'].'-'];$actions=[];
    foreach (['forward'=>['前进','fd','throttle','max'],'backward'=>['后退','bk','throttle','min'],'left'=>['左转向','lt','direction','max'],'right'=>['右转向','rt','direction','min']] as $key=>$spec) $actions[$key]=['label'=>$spec[0],'group'=>'vehicle','commands'=>['+'.$spec[1].'#'.$toward($spec[2],$spec[3]).'-'],'stops'=>$stops];
    foreach (['rotate_left'=>['原地左旋','rl'],'rotate_right'=>['原地右旋','rr'],'fire'=>['发射','C1']] as $key=>$spec) {
        $off='+'.$spec[1].'#1000-';
        $actions[$key]=['label'=>$spec[0],'group'=>'accessories','interaction'=>'hold','max_hold_ms'=>2000,'commands'=>['+'.$spec[1].'#2000-'],'stops'=>[$off]];
        $stops[]=$off;
    }
    return ['type'=>1,'label'=>'普通车辆','actions'=>$actions,'stops'=>$stops];
}
