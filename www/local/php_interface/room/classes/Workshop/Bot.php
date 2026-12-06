<?php
namespace Room\Workshop;

class Bot
{
    public function __construct(private Gateway $gateway,private $api,private bool $onboarding=false) {}
    private static function esc(string $s):string {return htmlspecialchars($s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
    private static function button(string $text,string $data):array {return ['text'=>$text,'callback_data'=>$data];}
    private function send(string $chat,string $text,array $buttons=[],?int $edit=null):void
    {
        $params=['chat_id'=>$chat,'text'=>str_replace('\\n',"\n",$text),'parse_mode'=>'HTML',
            'protect_content'=>true,'reply_markup'=>['inline_keyboard'=>$buttons]];
        if($edit!==null){
            $editParams=$params;unset($editParams['protect_content']);
            try{$this->api->call('editMessageText',$editParams+['message_id'=>$edit]);return;}
            catch(\Throwable $e){/* A stale/deleted message must never repeat an order write. */}
        }
        $this->api->call('sendMessage',$params);
    }
    /** Split before HTML escaping, preserving every size and note without breaking entities/tags. */
    public static function pages(array $lines,int $limit=2800):array
    {
        $pages=[];$part='';
        foreach($lines as $line){
            $line=(string)$line;
            $pieces=$line===''?['']:mb_str_split($line,180,'UTF-8');
            foreach($pieces as $piece){$piece=self::esc($piece)."\n";
                if(mb_strlen($part.$piece)>$limit&&$part!==''){$pages[]=rtrim($part);$part='';}
                $part.=$piece;
            }
        }
        if($part!==''||!$pages){$pages[]=rtrim($part);}return $pages;
    }
    private function card(string $actor,array $order,int $page=0,?int $edit=null,string $notice=''):void
    {
        $lines=['Статус: '.(Policy::LABELS[$order['status']]??$order['status']),
            'Ответственный: '.(($order['owner_label']??'')!==''?$order['owner_label'].(empty($order['owner_active'])?' (доступ отключён)':''):'не назначен')];
        if(($order['production_note']??'')!==''){$lines[]='';$lines[]='Заметка для производства:';$lines[]=$order['production_note'];}
        $lines[]='';$lines[]='Письма клиенту:';
        foreach($order['mail']??[] as $mail){$lines[]=(Policy::LABELS[$mail['status']]??$mail['status']).': '.$mail['label'];}
        if(empty($order['mail'])){$lines[]='В журнале нет уведомлений о готовности/отправке.';}
        if(in_array($order['status'],['RD','OT','LP'],true)&&!in_array($order['status'],array_column($order['mail']??[],'status'),true)){$lines[]='Запись о письме текущего статуса не найдена в журнале.';}
        foreach($order['items'] as $i=>$item){
            $lines[]='';$lines[]=($i+1).'. '.$item['name'];
            foreach(['article'=>'Артикул','color'=>'Цвет'] as $key=>$label){if(($item[$key]??'')!==''){$lines[]=$label.': '.$item[$key];}}
            if(!empty($item['size_lines'])){$lines[]='Размеры:';foreach($item['size_lines'] as $size){$lines[]=$size;}}
            elseif(!empty($item['sizes'])){$lines[]='Размеры: '.$item['sizes'];}
            elseif(isset($item['quantity'])){$lines[]='Количество: '.$item['quantity'];}
        }
        $pages=self::pages($lines);$page=max(0,min($page,count($pages)-1));
        $text=($notice!==''?self::esc($notice)."\n\n":'').'<b>Заказ №'.self::esc($order['number'])."</b>\n".self::esc($order['date'])."\n\n".$pages[$page];
        if(count($pages)>1){$text.="\n\nКарточка ".($page+1).' / '.count($pages);}
        $buttons=[];
        foreach(Policy::actions($order,$actor) as $status){$buttons[]=[self::button(Policy::LABELS[$status],'w:ask:'.$order['id'].':'.$status)];}
        if(in_array($order['status'],Policy::WORKING,true)&&empty($order['cancelled'])&&$order['payment_ready']){
            if(empty($order['owner_active'])){$buttons[]=[self::button('Взять в работу','w:claim:'.$order['id'])];}
            elseif(($order['owner_id']??'')===$actor||$this->gateway->isManager($actor)){$buttons[]=[self::button('Снять закрепление','w:release:'.$order['id'])];}
        }
        $nav=[];if($page>0){$nav[]=self::button('← Назад','w:card:'.$order['id'].':'.($page-1));}
        if($page<count($pages)-1){$nav[]=self::button('Далее →','w:card:'.$order['id'].':'.($page+1));}if($nav){$buttons[]=$nav;}
        $buttons[]=[self::button('История','w:history:'.$order['id'].':0'),self::button('Фото товара','w:photos:'.$order['id'].':0')];
        if(empty($order['cancelled'])){$buttons[]=[self::button('Сообщить о проблеме','w:problem:'.$order['id'])];}
        if($this->gateway->isManager($actor)){$buttons[]=[self::button('Заметка для производства','w:note:'.$order['id'])];}
        $buttons[]=[self::button('Обновить','w:card:'.$order['id'].':'.$page),self::button('Заказы','w:list:work:0')];
        $this->send($actor,$text,$buttons,$edit);
    }
    private function listing(string $actor,int $after=0,string $view='work',?int $edit=null):void
    {
        if(!isset(Views::LABELS[$view])){$view='work';}
        $page=$this->gateway->listOrders($after,$view,$actor);$buttons=[];
        foreach($page['orders'] as $order){
            $label='№'.$order['number'].' · '.(Policy::LABELS[$order['status']]??$order['status']).' · '.$order['date'];
            if(!empty($order['owner_label'])){$label.=' · '.$order['owner_label'];}
            $buttons[]=[self::button(mb_substr($label,0,110),'w:order:'.$order['id'])];
        }
        $nav=[];if($page['next']!==null){$nav[]=self::button('Следующие','w:list:'.$view.':'.$page['next']);}
        if($after>0){$nav[]=self::button('В начало','w:list:'.$view.':0');}if($nav){$buttons[]=$nav;}
        $filters=[];foreach(Views::LABELS as $key=>$label){$filters[]=self::button(($view===$key?'• ':'').$label,'w:list:'.$key.':0');}
        foreach(array_chunk($filters,2) as $row){$buttons[]=$row;}
        $buttons[]=[self::button('Поиск по номеру','w:find')];
        $this->send($actor,'<b>'.self::esc(Views::LABELS[$view])."</b>\n".($page['orders']?'Выберите заказ.':'Заказов в этом фильтре нет.'),$buttons,$edit);
    }
    private function history(string $actor,array $order,int $page,?int $edit):void
    {
        $rows=$this->gateway->history($order['id']);$lines=['Последние изменения заказа:'];
        foreach($rows as $r){$time=(new \DateTimeImmutable('@'.$r['time']))->setTimezone(new \DateTimeZone('Europe/Bratislava'))->format('d.m.Y H:i');$lines[]=$time.' (Bratislava) · '.$r['actor'];$lines[]=$r['text'];$lines[]='';}
        if(!$rows){$lines[]='Записей пока нет.';}
        $this->textPages($actor,'История заказа №'.$order['number'],$lines,'w:history:'.$order['id'].':',$page,$edit,[[self::button('К заказу','w:order:'.$order['id'])]]);
    }
    private function textPages(string $actor,string $title,array $lines,string $prefix,int $page,?int $edit,array $buttons=[]):void
    {
        $pages=self::pages($lines);$page=max(0,min($page,count($pages)-1));$nav=[];
        if($page>0){$nav[]=self::button('← Назад',$prefix.($page-1));}if($page<count($pages)-1){$nav[]=self::button('Далее →',$prefix.($page+1));}if($nav){$buttons[]=$nav;}
        $this->send($actor,'<b>'.self::esc($title)."</b>\n\n".$pages[$page],$buttons,$edit);
    }
    private function issue(string $actor,string $id,int $page=0,?int $edit=null):void
    {
        $row=$this->gateway->issue($actor,$id);if(!$row){$this->send($actor,'Обращение недоступно.');return;}
        $buttons=[[self::button('К заказу','w:order:'.$row['ORDER_ID']),self::button('Обновить','w:issue:'.$id.':'.$page)]];
        if($row['STATE']==='open'&&$this->gateway->isManager($actor)){$buttons[]=[self::button('Решено — закрыть','w:resolve:'.$id)];}
        $deliveryLabels=['pending'=>'В очереди менеджеру','sending'=>'Отправка менеджеру','sent'=>'Отправлено менеджеру','uncertain'=>'Нужна проверка отправки','cancelled'=>'Отправка отменена'];
        $deliveries=array_map(static fn($state)=>$deliveryLabels[$state]??'Нужна проверка',$row['deliveries']??[]);
        $this->textPages($actor,'Обращение '.substr($id,0,8),['Заказ: '.($row['order_number']??$row['ORDER_ID']),'Сотрудник: '.$row['actor_label'],
            'Тема: '.(Workspace::TOPICS[$row['KIND']]??$row['KIND']),'Статус: '.($row['STATE']==='open'?'Открыто':'Закрыто'),
            'Доставка: '.($deliveries?implode('; ',$deliveries):'Ожидает отправки менеджеру'),'',$row['COMMENT']],
            'w:issue:'.$id.':',$page,$edit,$buttons);
    }
    public function handle(array $update,?int $now=null):void
    {
        $now??=time();$callback=$update['callback_query']??null;$message=$callback['message']??$update['message']??null;
        $from=$callback['from']??$message['from']??null;
        if(!is_array($message)||!is_array($from)||!empty($from['is_bot'])||($message['chat']['type']??'')!=='private'){return;}
        $actor=(string)($from['id']??'');$chat=(string)($message['chat']['id']??'');
        if(!preg_match('/^[1-9]\d{0,18}$/D',$actor)||$chat!==$actor){return;}
        $text=trim((string)($message['text']??''));$data=(string)($callback['data']??'');
        $edit=$callback&&isset($message['message_id'])?(int)$message['message_id']:null;
        if($callback){try{$this->api->call('answerCallbackQuery',['callback_query_id'=>(string)$callback['id']]);}catch(\Throwable $e){}}
        if($this->onboarding||!$this->gateway->isAllowed($actor)){$this->send($actor,'Доступ к заказам не предоставлен. Ваш Telegram ID: <code>'.$actor.'</code>. Передайте этот номер администратору.');return;}
        if($callback){$this->gateway->cancelInput($actor);}
        if($text==='/cancel'||$data==='w:inputcancel'){$this->gateway->cancelInput($actor);$this->send($actor,'Ввод отменён.');return;}
        if(!$callback&&in_array($text,['/start','/orders','/help','Заказы в работе'],true)){$this->gateway->cancelInput($actor);$this->listing($actor);return;}
        if(!$callback&&$text==='/id'){$this->send($actor,'Ваш Telegram ID: <code>'.$actor.'</code>.');return;}
        if($data==='w:find'||$text==='/find'){$this->gateway->cancelInput($actor);$this->send($actor,'Отправьте номер заказа, например 2877.',[],$edit);return;}
        if(!$callback&&$this->gateway->pendingInput($actor,$now)){
            if(str_starts_with($text,'/')){$this->send($actor,'Введите текст или используйте /cancel для отмены.');return;}
            $r=$this->gateway->submitInput($actor,$text,(int)($update['update_id']??-1),$now);
            if($r['result']==='issue'){$this->send($actor,'Обращение сохранено. Результат отправки менеджеру доступен в журнале.',[[self::button('Открыть обращение','w:issue:'.$r['id'].':0')]]);}
            elseif($r['result']==='note'){$o=$this->gateway->getOrder($r['order_id']);if($o){$this->card($actor,$o,0,null,'Заметка сохранена.');}}
            elseif($r['result']==='length'){$this->send($actor,'Отправьте текст от 1 до '.$r['limit'].' символов. /cancel — отмена.');}
            else{$this->send($actor,'Ввод недоступен или истёк. Откройте заказ заново.');}return;
        }
        if($callback&&preg_match('/^w:(confirm|cancel):([a-f0-9]{32})$/D',$data,$m)){
            if($m[1]==='cancel'){$ok=$this->gateway->cancel($m[2],$actor);$this->send($actor,$ok?'Подтверждение отменено. Статус заказа не изменён.':'Подтверждение уже недоступно. Откройте заказ и проверьте его текущий статус.',[],$edit);return;}
            $r=$this->gateway->confirm($m[2],$actor,$now);
            if($r['result']==='applied'){$o=$this->gateway->findNumber($r['number']);if($o){$this->card($actor,$o,0,$edit,'Статус сохранён: '.Policy::LABELS[$r['status']].'.');return;}}
            $this->send($actor,match($r['result']){
                'used'=>'Это подтверждение уже обработано. Повторного изменения не было.',
                'expired'=>'Время подтверждения истекло. Откройте заказ заново.',
                'stale'=>'Заказ изменился. Откройте его заново и проверьте актуальные данные.',
                'forbidden'=>'Доступ к изменению закрыт.',
                'uncertain'=>'Результат изменения требует проверки в Битриксе. Автоматического повтора не будет.',
                default=>'Изменение недоступно. Откройте заказ заново.',
            },[],$edit);return;
        }
        if(preg_match('/^w:list:(work|ready|pickup|mine|archive):(\d{1,10})$/D',$data,$m)){$this->listing($actor,(int)$m[2],$m[1],$edit);return;}
        if(preg_match('/^w:list:(\d{1,10})$/D',$data,$m)){$this->listing($actor,(int)$m[1],'work',$edit);return;}
        if(preg_match('/^w:issue:([a-f0-9]{32}):(\d{1,4})$/D',$data,$m)){$this->issue($actor,$m[1],(int)$m[2],$edit);return;}
        if(preg_match('/^w:resolve:([a-f0-9]{32})$/D',$data,$m)){$ok=$this->gateway->closeIssue($actor,$m[1]);if($ok){$this->issue($actor,$m[1],0,$edit);}else{$this->send($actor,'Закрыть обращение может менеджер.');}return;}
        if(preg_match('/^#?([1-9]\d{0,11})$/D',$text,$m)){$o=$this->gateway->findNumber($m[1]);if($o){$this->card($actor,$o);}else{$this->send($actor,'Заказ для работы швеи не найден.');}return;}
        if(preg_match('/^w:(order|card|history|photos|claim|release|problem|note|ask):([1-9]\d{0,9})(?::([A-Za-z0-9]+))?$/D',$data,$m)){
            $o=$this->gateway->getOrder((int)$m[2]);if(!$o){$this->send($actor,'Заказ для работы швеи не найден.');return;}$arg=$m[3]??'0';
            switch($m[1]){
                case 'order':case 'card':$this->card($actor,$o,ctype_digit($arg)?(int)$arg:0,$edit);return;
                case 'history':$this->history($actor,$o,(int)$arg,$edit);return;
                case 'claim':case 'release':
                    $r=$this->gateway->claim($actor,$o['id'],$m[1]==='release');
                    $notice=match($r['result']){'claimed'=>'Заказ закреплён за вами.','released'=>'Закрепление снято.','taken'=>'Заказ уже взял другой сотрудник.',default=>'Действие сейчас недоступно.'};
                    $fresh=$this->gateway->getOrder($o['id']);if($fresh){$this->card($actor,$fresh,0,$edit,$notice);}return;
                case 'note':
                    if($this->gateway->beginInput($actor,$o['id'],'note',$now)){$this->send($actor,'Введите производственную заметку (до 2000 символов). Для очистки отправьте «-». /cancel — отмена.',[[self::button('Отмена','w:inputcancel')]],$edit);}else{$this->send($actor,'Заметки редактирует менеджер.');}return;
                case 'problem':
                    if(isset(Workspace::TOPICS[$arg])){
                        if($this->gateway->beginInput($actor,$o['id'],$arg,$now)){$this->send($actor,'Тема: '.self::esc(Workspace::TOPICS[$arg])."\nВведите комментарий до 1000 символов. /cancel — отмена.",[[self::button('Отмена','w:inputcancel')]],$edit);}else{$this->send($actor,'Обращение сейчас недоступно.');}return;
                    }
                    $buttons=[];foreach(Workspace::TOPICS as $key=>$label){$buttons[]=[self::button($label,'w:problem:'.$o['id'].':'.$key)];}$buttons[]=[self::button('К заказу','w:order:'.$o['id'])];
                    $this->send($actor,'Что нужно сообщить по заказу №'.self::esc($o['number']).'?',$buttons,$edit);return;
                case 'photos':
                    $photos=array_values(array_filter($o['items'],static fn($i)=>Pictures::safeUrl($i['photo_url']??'')));
                    if(!$photos){$this->send($actor,'Для выбранных товаров фото не найдено.',[[self::button('К заказу','w:order:'.$o['id'])]],$edit);return;}
                    $idx=max(0,min((int)$arg,count($photos)-1));$p=$photos[$idx];$buttons=[[self::button('К заказу','w:order:'.$o['id'])]];
                    if($idx<count($photos)-1){$buttons[]=[self::button('Следующее фото','w:photos:'.$o['id'].':'.($idx+1))];}
                    $caption='Заказ №'.$o['number']."\n".mb_substr($p['name'],0,180)."\nАртикул: ".($p['article']??'')."\nЦвет в заказе: ".($p['color']??'');
                    if(!empty($p['photo_is_model'])){$caption.="\nФото модели товара. Цвет проверяйте по данным заказа.";}
                    try{$this->api->call('sendPhoto',['chat_id'=>$actor,'photo'=>$p['photo_url'],'caption'=>mb_substr($caption,0,900),'protect_content'=>true,'reply_markup'=>['inline_keyboard'=>$buttons]]);}
                    catch(\Throwable $e){$this->send($actor,'Не удалось загрузить фото. Попробуйте позже.',[[self::button('К заказу','w:order:'.$o['id'])]]);}return;
                case 'ask':
                    if(!in_array($arg,Policy::actions($o,$actor),true)){$this->send($actor,'Это действие сейчас недоступно. Откройте заказ заново.');return;}
                    $token=$this->gateway->request($actor,$o,$arg,$now);
                    $this->send($actor,'<b>Подтвердите изменение</b>\nЗаказ №'.self::esc($o['number']).'\n'.self::esc(Policy::LABELS[$o['status']]??$o['status']).' → '.self::esc(Policy::LABELS[$arg]).'\nПосле сохранения Битрикс обработает уведомления этого статуса.',
                        [[self::button('Подтвердить','w:confirm:'.$token),self::button('Отмена','w:cancel:'.$token)]],$edit);return;
            }
        }
        $this->send($actor,'Отправьте номер заказа или выберите действие.',[[self::button('Заказы в работе','w:list:work:0'),self::button('Поиск по номеру','w:find')]]);
    }
}
