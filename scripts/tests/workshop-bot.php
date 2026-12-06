<?php
if (PHP_SAPI !== 'cli') { exit(1); }
require dirname(__DIR__,2).'/www/local/php_interface/room/autoload.php';
use Room\Workshop\{Gateway,Policy,Bot,Views,Pictures};
class WorkshopTestApi
{
    public array $calls=[];
    public bool $failEdit=false;
    public function call(string $method,array $params=[]): array { $this->calls[]=[$method,$params];if($method==='editMessageText'&&$this->failEdit){throw new RuntimeException('Stale message');}return ['ok'=>true,'result'=>['message_id'=>1]]; }
    public function message(): array { $a=array_values(array_filter($this->calls,fn($c)=>in_array($c[0],['sendMessage','editMessageText'],true)));return end($a)[1]; }
}
class WorkshopTestGateway implements Gateway
{
    public array $allowed=['1001'=>true,'1002'=>true],$orders=[],$actions=[];
    public int $reads=0,$saves=0;
    public array $contexts=[],$issues=[],$events=[];
    public function isAllowed(string $actor): bool { return $this->allowed[$actor]??false; }
    public function listOrders(int $after,string $view='work',string $actor=''): array { $this->reads++;return ['orders'=>array_values(array_filter($this->orders,fn($o)=>($after===0||$o['id']<$after)&&Views::matches($o,$view,$actor,time(),90))),'next'=>null]; }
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
        $this->orders[$o['id']]['mail']=[['status'=>$a['TARGET_STATUS'],'state'=>'N','label'=>'В очереди']];
        $this->events[$o['id']][]=['time'=>$now,'actor'=>$actor,'text'=>$o['status'].' → '.$a['TARGET_STATUS']];
        return ['result'=>'applied','number'=>$o['number'],'status'=>$a['TARGET_STATUS']];
    }
    public function cancel(string $token,string $actor): bool
    {
        if(isset($this->actions[$token])&&$this->actions[$token]['USER_ID']===$actor&&$this->actions[$token]['STATE']==='pending'){$this->actions[$token]['STATE']='cancelled';return true;}return false;
    }
    public function revoke(string $actor): void
    {
        $this->allowed[$actor]=false;unset($this->contexts[$actor]);foreach($this->actions as &$a)if($a['USER_ID']===$actor&&$a['STATE']==='pending')$a['STATE']='cancelled';unset($a);
    }
    public function isManager(string $actor): bool {return $actor==='1001'&&$this->isAllowed($actor);}
    public function claim(string $actor,int $order,bool $release=false):array {
        if(!$this->isAllowed($actor)||!isset($this->orders[$order]))return ['result'=>'forbidden'];
        $o=&$this->orders[$order];$owner=$o['owner_id']??'';
        if($owner!==''&&$owner!==$actor&&$this->isAllowed($owner)&&!($release&&$this->isManager($actor)))return ['result'=>'taken'];
        $o['owner_id']=$release?'':$actor;$o['owner_label']=$release?'':'Сотрудник '.$actor;$o['owner_active']=!$release;$o['work_revision']=bin2hex(random_bytes(8));
        return ['result'=>$release?'released':'claimed'];
    }
    public function history(int $order):array{return $this->events[$order]??[];}
    public function beginInput(string $actor,int $order,string $kind,int $now):bool {
        if(!$this->isAllowed($actor)||!isset($this->orders[$order])||($kind==='note'&&!$this->isManager($actor)))return false;
        $this->contexts[$actor]=['ORDER_ID'=>$order,'KIND'=>$kind,'expiry'=>$now+600];return true;
    }
    public function pendingInput(string $actor,int $now):?array {return $this->isAllowed($actor)&&isset($this->contexts[$actor])&&$this->contexts[$actor]['expiry']>$now?$this->contexts[$actor]:null;}
    public function cancelInput(string $actor):void{unset($this->contexts[$actor]);}
    public function submitInput(string $actor,string $text,int $update,int $now):array {
        $ctx=$this->pendingInput($actor,$now);if(!$ctx)return ['result'=>'expired'];
        if($text===''||mb_strlen($text)>($ctx['KIND']==='note'?2000:1000))return ['result'=>'length','limit'=>$ctx['KIND']==='note'?2000:1000];
        $this->cancelInput($actor);$id=$ctx['ORDER_ID'];
        if($ctx['KIND']==='note'){$this->orders[$id]['production_note']=$text;return ['result'=>'note','order_id'=>$id];}
        $key=substr(hash('sha256',$actor.':'.$update),0,32);$this->issues[$key]=['ID'=>$key,'ORDER_ID'=>$id,'ACTOR_ID'=>$actor,'KIND'=>$ctx['KIND'],'COMMENT'=>$text,'STATE'=>'open','actor_label'=>$actor];return ['result'=>'issue','id'=>$key,'order_id'=>$id];
    }
    public function issue(string $actor,string $id):?array {$r=$this->issues[$id]??null;return $r&&($r['ACTOR_ID']===$actor||$this->isManager($actor))?$r:null;}
    public function closeIssue(string $actor,string $id):bool {if(!$this->isManager($actor)||!isset($this->issues[$id]))return false;$this->issues[$id]['STATE']='closed';return true;}
}
$count=0;
function workshop_check(string $name,bool $ok): void { global $count;if(!$ok)throw new RuntimeException('FAIL: '.$name);$count++;echo "PASS: $name\n"; }
function workshop_order(string $status='N',bool $pickup=false): array
{
    return ['id'=>2876,'number'=>'2876','site'=>'s1','date'=>'01.12.2026','status'=>$status,
        'custom_net'=>true,'cancelled'=>false,'payment_ready'=>true,'pickup'=>$pickup,'blocked_change'=>false,
        'created_ts'=>time()-86400,'modified'=>'01.12.2026 10:00:00','delivery_ids'=>[$pickup?20:18],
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
$b->handle(workshop_update('/orders','1002'),1002);workshop_check('the second employee remains enabled',$g->isAllowed('1002')&&str_contains($a->message()['text'],'В работе'));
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
workshop_check('oversized catalog card stays within Telegram text limit and is paginated',mb_strlen($a->message()['text'])<4096&&str_contains($a->message()['text'],'Карточка 1 /'));
[$g,$a,$b]=workshop_setup();$b->handle(workshop_callback('w:ask:2876:RD'),1000);$token=array_key_first($g->actions);
$u=workshop_callback('w:confirm:'.$token);$u['callback_query']['message']['message_id']=55;$b->handle($u,1001);
workshop_check('confirmation replaces message with fresh card and next action',$a->calls[array_key_last($a->calls)][0]==='editMessageText'&&str_contains($a->message()['text'],'Статус сохранён')&&$a->message()['reply_markup']['inline_keyboard'][0][0]['callback_data']==='w:ask:2876:OT');
workshop_check('queued mail is distinct from a saved status',str_contains($a->message()['text'],'В очереди'));
$g->orders[2876]['mail'][0]['label']='Отправлено: принято почтовым сервером';$b->handle(workshop_callback('w:card:2876:0'),1002);
workshop_check('refresh reads updated mail state without saving order',str_contains($a->message()['text'],'принято почтовым сервером')&&$g->saves===1);
$a->failEdit=true;$b->handle($u,1003);workshop_check('edit failure after duplicate confirmation never repeats native save',$g->saves===1);
[$g,$a,$b]=workshop_setup();$b->handle(workshop_callback('w:claim:2876','1002'),1000);
workshop_check('claim stores owner without changing native order',$g->orders[2876]['owner_id']==='1002'&&$g->saves===0);
$b->handle(workshop_callback('w:ask:2876:RD','1001'),1001);workshop_check('another employee cannot change an assigned order',$g->actions===[]);
$b->handle(workshop_callback('w:claim:2876','1001'),1001);workshop_check('second claim cannot overwrite current employee',$g->orders[2876]['owner_id']==='1002');
$b->handle(workshop_callback('w:release:2876','1001'),1002);workshop_check('manager can release an employee assignment',$g->orders[2876]['owner_id']==='');
[$g,$a,$b]=workshop_setup();$b->handle(workshop_callback('w:ask:2876:RD'),1000);$token=array_key_first($g->actions);$g->claim('1002',2876);
$b->handle(workshop_callback('w:confirm:'.$token),1001);workshop_check('claim invalidates a previously opened status confirmation',$g->saves===0);
[$g,$a,$b]=workshop_setup();$b->handle(workshop_callback('w:note:2876','1002'),1000);workshop_check('employee cannot enter a production note',$g->contexts===[]);
$b->handle(workshop_callback('w:note:2876'),1000);$b->handle(workshop_update('Шить <двойной> край'),1001);
workshop_check('manager note is saved and escaped in fresh card',$g->orders[2876]['production_note']==='Шить <двойной> край'&&str_contains($a->message()['text'],'&lt;двойной&gt;')&&$g->saves===0);
[$g,$a,$b]=workshop_setup();$b->handle(workshop_callback('w:problem:2876:material','1002'),1000);$u=workshop_update('Нет белого материала','1002');$u['update_id']=455;$b->handle($u,1001);$id=array_key_first($g->issues);
workshop_check('problem conversation stores type, comment and employee without changing order',count($g->issues)===1&&$g->issues[$id]['KIND']==='material'&&$g->issues[$id]['ACTOR_ID']==='1002'&&$g->saves===0);
$b->handle($u,1002);workshop_check('replayed issue message cannot create a duplicate',count($g->issues)===1);
$b->handle(workshop_callback('w:resolve:'.$id,'1002'),1003);workshop_check('employee cannot close manager issue',$g->issues[$id]['STATE']==='open');
$b->handle(workshop_callback('w:resolve:'.$id),1004);workshop_check('manager can resolve issue',$g->issues[$id]['STATE']==='closed');
$b->handle(workshop_callback('w:problem:2876:error','1002'),1005);$b->handle(workshop_update('/cancel','1002'),1006);workshop_check('input cancellation removes pending context',!isset($g->contexts['1002']));
$b->handle(workshop_callback('w:problem:2876:error','1002'),1006);$b->handle(workshop_update('/find','1002'),1006);
workshop_check('search command exits text input without submitting it',!isset($g->contexts['1002'])&&count($g->issues)===1);
$b->handle(workshop_callback('w:problem:2876:error','1002'),1007);$g->revoke('1002');$g->allowed['1002']=true;$b->handle(workshop_update('старый комментарий','1002'),1008);
workshop_check('revoked and reenabled employee cannot submit an old input',count($g->issues)===1);
[$g,$a,$b]=workshop_setup();$g->orders[2876]['items'][0]['photo_url']='https://luxsol.sk/upload/test/photo.jpg';$b->handle(workshop_callback('w:photos:2876:0'),1000);
workshop_check('photo uses selected item and permitted site image URL',$a->calls[array_key_last($a->calls)][0]==='sendPhoto'&&str_contains($a->calls[array_key_last($a->calls)][1]['caption'],'Biela'));
foreach(['http://luxsol.sk/upload/x.jpg','https://evil.test/upload/x.jpg','https://luxsol.sk@evil.test/upload/x.jpg','https://user@luxsol.sk/upload/x.jpg','https://luxsol.sk/upload/%2e%2e/x.jpg','https://luxsol.sk/local/settings.jpg'] as $bad){workshop_check('reject unsafe photo URL '.parse_url($bad,PHP_URL_HOST),!Pictures::safeUrl($bad));}
[$g,$a,$b]=workshop_setup();$g->events[2876]=[['time'=>time(),'actor'=>'Сотрудник 2','text'=>'Принят → Готово к отправке']];$b->handle(workshop_callback('w:history:2876:0'),1000);
workshop_check('history displays employee and transition',str_contains($a->message()['text'],'Сотрудник 2')&&str_contains($a->message()['text'],'Принят →'));
$base=workshop_order();$clock=time();
workshop_check('working view excludes old orders',!Views::matches(array_replace($base,['created_ts'=>$clock-91*86400]),'work','1001',$clock,90));
workshop_check('old open orders have an archive view',Views::matches(array_replace($base,['created_ts'=>$clock-91*86400]),'archive','1001',$clock,90));
workshop_check('ready view includes readiness status',Views::matches(array_replace($base,['status'=>'RD']),'ready','1001',$clock,90));
workshop_check('pickup view includes ready pickup orders',Views::matches(array_replace($base,['status'=>'LP','pickup'=>true]),'pickup','1001',$clock,90));
workshop_check('mine view is bound to the employee',Views::matches(array_replace($base,['owner_id'=>'1001']),'mine','1001',$clock,90)&&!Views::matches(array_replace($base,['owner_id'=>'1002']),'mine','1001',$clock,90));
$chunks=Bot::pages(array_fill(0,200,'Размер 2 × 1 m — 3 ks & <край>'));
workshop_check('long composition pagination retains every dimension',count($chunks)>1&&substr_count(implode("\n",$chunks),'Размер 2 × 1 m')===200&&max(array_map('mb_strlen',$chunks))<3000);
foreach($a->calls as [$method,$params]){foreach($params['reply_markup']['inline_keyboard']??[] as $row){foreach($row as $button){if(strlen($button['callback_data'])>64){throw new RuntimeException('Oversized callback');}}}}
workshop_check('new menus keep Telegram callback payloads within limit',true);
echo "$count checks passed. No Telegram requests, DPD, SMS or real order saves.\n";
