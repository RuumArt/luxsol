<?php
if (PHP_SAPI !== 'cli') { exit(1); }
require dirname(__DIR__,2).'/www/local/php_interface/room/autoload.php';
use Room\Workshop\{Gateway,Policy,Bot};
class WorkshopTestApi
{
    public array $calls=[];
    public function call(string $method,array $params=[]): array { $this->calls[]=[$method,$params];return ['ok'=>true,'result'=>['message_id'=>1]]; }
    public function message(): array { $a=array_values(array_filter($this->calls,fn($c)=>$c[0]==='sendMessage'));return end($a)[1]; }
}
class WorkshopTestGateway implements Gateway
{
    public array $allowed=['1001'=>true,'1002'=>true],$orders=[],$actions=[];
    public int $reads=0,$saves=0;
    public function isAllowed(string $actor): bool { return $this->allowed[$actor]??false; }
    public function listOrders(int $after): array { $this->reads++;return ['orders'=>array_values(array_filter($this->orders,fn($o)=>$o['id']>$after&&Policy::actions($o))),'next'=>null]; }
    public function findNumber(string $number): ?array { $this->reads++;foreach($this->orders as $o)if($o['number']===$number)return $o;return null; }
    public function getOrder(int $id): ?array { $this->reads++;return $this->orders[$id]??null; }
    public function request(string $actor,array $order,string $target,int $now): string
    {
        $token=bin2hex(random_bytes(16));$this->actions[$token]=['USER_ID'=>$actor,'STATE'=>'pending',
            'SNAPSHOT'=>Policy::fingerprint($order),'TARGET_STATUS'=>$target,'ORDER_ID'=>$order['id'],'expires_ts'=>$now+300];return $token;
    }
    public function confirm(string $token,string $actor,int $now): array
    {
        if(!$this->isAllowed($actor)||!isset($this->actions[$token]))return ['result'=>'forbidden'];
        $a=&$this->actions[$token];$o=$this->orders[$a['ORDER_ID']]??null;
        $error=Policy::confirmationError($a,$actor,$o,$now);if($error)return ['result'=>$error];
        $a['STATE']='applied';$this->orders[$o['id']]['status']=$a['TARGET_STATUS'];$this->saves++;
        return ['result'=>'applied','number'=>$o['number'],'status'=>$a['TARGET_STATUS']];
    }
    public function cancel(string $token,string $actor): bool
    {
        if(isset($this->actions[$token])&&$this->actions[$token]['USER_ID']===$actor&&$this->actions[$token]['STATE']==='pending'){$this->actions[$token]['STATE']='cancelled';return true;}return false;
    }
    public function revoke(string $actor): void
    {
        $this->allowed[$actor]=false;foreach($this->actions as &$a)if($a['USER_ID']===$actor&&$a['STATE']==='pending')$a['STATE']='cancelled';unset($a);
    }
}
$count=0;
function workshop_check(string $name,bool $ok): void { global $count;if(!$ok)throw new RuntimeException('FAIL: '.$name);$count++;echo "PASS: $name\n"; }
function workshop_order(string $status='N',bool $pickup=false): array
{
    return ['id'=>2876,'number'=>'2876','site'=>'s1','date'=>'01.12.2026','status'=>$status,
        'custom_net'=>true,'cancelled'=>false,'payment_ready'=>true,'pickup'=>$pickup,'blocked_change'=>false,
        'modified'=>'01.12.2026 10:00:00','delivery_ids'=>[$pickup?20:18],
        'items'=>[['name'=>'Sieť <PP>','article'=>'420111','color'=>'Biela','sizes'=>'2 × 1 m × 1 ks.']]];
}
function workshop_update(string $text,string $actor='1001'): array { return ['update_id'=>1,'message'=>['from'=>['id'=>$actor,'is_bot'=>false],'chat'=>['id'=>$actor,'type'=>'private'],'text'=>$text]]; }
function workshop_callback(string $data,string $actor='1001'): array { return ['update_id'=>2,'callback_query'=>['id'=>'callback123','from'=>['id'=>$actor,'is_bot'=>false],'data'=>$data,'message'=>['chat'=>['id'=>$actor,'type'=>'private']]]]; }
function workshop_setup(): array { $g=new WorkshopTestGateway();$g->orders[2876]=workshop_order();$a=new WorkshopTestApi();return [$g,$a,new Bot($g,$a)]; }
workshop_check('courier readiness never calls DPD',Policy::actions(workshop_order())===['RD']);
workshop_check('ready courier order may be shipped',Policy::actions(workshop_order('RD'))===['OT']);
workshop_check('DPD requested order may be marked ready or shipped',Policy::actions(workshop_order('RE'))===['RD','OT']);
workshop_check('pickup order has only pickup action',Policy::actions(workshop_order('N',true))===['LP']);
foreach(['OT','LP','F','UNKNOWN'] as $s)workshop_check('no backwards transition from '.$s,Policy::actions(workshop_order($s))===[]);
foreach(['cancelled'=>true,'custom_net'=>false,'payment_ready'=>false,'blocked_change'=>true,'delivery_ambiguous'=>true,'site'=>'other'] as $k=>$v){$o=workshop_order();$o[$k]=$v;workshop_check('reject '.$k,Policy::actions($o)===[]);}
[$g,$a,$b]=workshop_setup();$b->handle(workshop_update('/start','3003'),1000);
workshop_check('unauthorised start reveals only own ID',str_contains($a->message()['text'],'3003')&&!str_contains($a->message()['text'],'2876')&&$g->reads===0);
[$g,$a,$b]=workshop_setup();$u=workshop_update('/orders');$u['message']['chat']=['type'=>'group','id'=>'-100'];$b->handle($u,1000);
workshop_check('group chats cannot read or change orders',$g->reads===0&&$a->calls===[]);
[$g,$a,$b]=workshop_setup();$b=new Bot($g,$a,true);$b->handle(workshop_update('/orders'),1000);
workshop_check('onboarding hides orders even from an enabled employee',$g->reads===0&&str_contains($a->message()['text'],'1001'));
[$g,$a,$b]=workshop_setup();$b->handle(workshop_update('/orders'),1000);
workshop_check('work list has order buttons',$a->message()['reply_markup']['inline_keyboard'][0][0]['callback_data']==='w:order:2876');
$b->handle(workshop_update('2876'),1000);
workshop_check('number search shows material and safely escapes catalog HTML',str_contains($a->message()['text'],'Sieť &lt;PP&gt;')&&str_contains($a->message()['text'],'420111'));
workshop_check('card has no prices or customer contacts',!str_contains($a->message()['text'],'€')&&!str_contains($a->message()['text'],'@'));
workshop_check('card contains only the permitted ready action',$a->message()['reply_markup']['inline_keyboard'][0][0]['callback_data']==='w:ask:2876:RD');
$b->handle(workshop_callback('w:ask:2876:RE'),1000);workshop_check('forged DPD button has no effect',$g->saves===0&&$g->actions===[]);
$b->handle(workshop_callback('w:ask:2876:RD'),1000);$token=array_key_first($g->actions);
workshop_check('requesting a change does not save an order',$g->saves===0&&$g->actions[$token]['STATE']==='pending');
workshop_check('confirmation and cancellation are explicit',count($a->message()['reply_markup']['inline_keyboard'][0])===2&&str_contains($a->message()['text'],'Подтвердите'));
foreach($a->message()['reply_markup']['inline_keyboard'][0] as $button)workshop_check('callback payload stays within Telegram byte limit',strlen($button['callback_data'])<=64);
$b->handle(workshop_callback('w:confirm:'.$token,'1002'),1001);workshop_check('another enabled employee cannot confirm this employee request',$g->saves===0);
$b->handle(workshop_callback('w:confirm:'.$token),1001);workshop_check('first confirmation performs one native-save request',$g->saves===1&&$g->orders[2876]['status']==='RD');
$b->handle(workshop_callback('w:confirm:'.$token),1002);workshop_check('duplicate callback cannot repeat status effects',$g->saves===1);
$b=new Bot($g,$a);$b->handle(workshop_callback('w:confirm:'.$token),1003);workshop_check('controller restart cannot reuse persisted confirmation',$g->saves===1);
[$g,$a,$b]=workshop_setup();$b->handle(workshop_callback('w:ask:2876:RD'),1000);$token=array_key_first($g->actions);
$b->handle(workshop_callback('w:cancel:'.$token),1001);$b->handle(workshop_callback('w:confirm:'.$token),1002);
workshop_check('cancelled confirmation never changes an order',$g->saves===0);
[$g,$a,$b]=workshop_setup();$b->handle(workshop_callback('w:ask:2876:RD'),1000);$token=array_key_first($g->actions);$g->orders[2876]['items'][0]['sizes']='3 × 1 m × 1 ks.';
$b->handle(workshop_callback('w:confirm:'.$token),1001);workshop_check('changed basket invalidates the displayed confirmation',$g->saves===0&&str_contains($a->message()['text'],'изменился'));
[$g,$a,$b]=workshop_setup();$b->handle(workshop_callback('w:ask:2876:RD'),1000);$token=array_key_first($g->actions);$g->orders[2876]['status']='OT';
$b->handle(workshop_callback('w:confirm:'.$token),1001);workshop_check('manager status change cannot be overwritten by an old card',$g->saves===0);
[$g,$a,$b]=workshop_setup();$b->handle(workshop_callback('w:ask:2876:RD'),1000);$token=array_key_first($g->actions);
$b->handle(workshop_callback('w:confirm:'.$token),1300);workshop_check('five-minute confirmation expires at the boundary',$g->saves===0&&str_contains($a->message()['text'],'истекло'));
[$g,$a,$b]=workshop_setup();$b->handle(workshop_callback('w:ask:2876:RD'),1000);$token=array_key_first($g->actions);$g->revoke('1001');
$b->handle(workshop_callback('w:confirm:'.$token),1001);workshop_check('revoked employee cannot use an old confirmation',$g->saves===0);
$b->handle(workshop_update('/orders','1002'),1002);workshop_check('the second employee remains enabled',$g->isAllowed('1002')&&str_contains($a->message()['text'],'Заказы в работе'));
$g->allowed['1001']=true;$b->handle(workshop_callback('w:confirm:'.$token),1003);workshop_check('reenabling employee does not restore old confirmations',$g->saves===0);
[$g,$a,$b]=workshop_setup();$g->orders[2876]=workshop_order('N',true);$b->handle(workshop_callback('w:ask:2876:LP'),1000);$token=array_key_first($g->actions);$b->handle(workshop_callback('w:confirm:'.$token),1001);
workshop_check('pickup confirmation saves pickup status only',$g->orders[2876]['status']==='LP'&&$g->saves===1);
[$g,$a,$b]=workshop_setup();$g->orders[2876]=workshop_order('RD');$b->handle(workshop_callback('w:ask:2876:OT'),1000);$token=array_key_first($g->actions);$b->handle(workshop_callback('w:confirm:'.$token),1001);
workshop_check('shipping confirmation saves shipped status',$g->orders[2876]['status']==='OT'&&$g->saves===1);
[$g,$a,$b]=workshop_setup();$b->handle(workshop_update('999999'),1000);workshop_check('unknown order does not disclose another record',str_contains($a->message()['text'],'не найден'));
[$g,$a,$b]=workshop_setup();$b->handle(workshop_update('/id'),1000);
workshop_check('enabled employee can obtain own ID without reading orders',str_contains($a->message()['text'],'1001')&&$g->reads===0);
[$g,$a,$b]=workshop_setup();$b->handle(workshop_callback('w:ask:2876:RD'),1000);$token=array_key_first($g->actions);
$b->handle(workshop_callback('w:confirm:'.$token),1001);$b->handle(workshop_callback('w:cancel:'.$token),1002);
workshop_check('late cancellation never claims an applied status was undone',$g->saves===1&&str_contains($a->message()['text'],'текущий статус'));
[$g,$a,$b]=workshop_setup();$g->orders[2876]['items']=array_fill(0,20,['name'=>str_repeat('&',100),'article'=>str_repeat('&',160),'color'=>str_repeat('&',160),'sizes'=>str_repeat('&',160)]);
$b->handle(workshop_update('2876'),1000);
workshop_check('oversized catalog card stays within Telegram text limit',mb_strlen($a->message()['text'])<4096&&str_contains($a->message()['text'],'часть состава'));
echo "$count checks passed. No Telegram requests, DPD, SMS or real order saves.\n";
