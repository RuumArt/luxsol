<?php
namespace Room\Workshop;

class Pictures
{
    public static function safeUrl(string $url): bool
    {
        $p=parse_url($url);
        return $p!==false&&($p['scheme']??'')==='https'&&($p['host']??'')==='luxsol.sk'
            &&!isset($p['user'])&&!isset($p['pass'])&&!isset($p['port'])&&!isset($p['query'])&&!isset($p['fragment'])
            &&!str_contains(rawurldecode($p['path']??''),'..')
            &&(bool)preg_match('~^/upload/[A-Za-z0-9_./%\-]+\.(?:png|jpe?g|webp)$~iD',$p['path']??'');
    }
    public static function forProduct(int $id, bool &$model = false): string
    {
        if(!\Bitrix\Main\Loader::includeModule('iblock')){return '';}
        // Use the selected product/offer photo. A different variant's photo can misrepresent its colour.
        $r=\CIBlockElement::GetList([],['ID'=>$id],false,false,['ID','PREVIEW_PICTURE','DETAIL_PICTURE'])->Fetch();
        if(!$r){return '';}
        $picture=(int)($r['PREVIEW_PICTURE']?:$r['DETAIL_PICTURE']);
        $model=false;
        if($picture===0&&\Bitrix\Main\Loader::includeModule('catalog')){
            $parent=\CCatalogSKU::GetProductInfo($id);
            if(is_array($parent)){
                $r=\CIBlockElement::GetList([],['ID'=>$parent['ID']],false,false,['ID','PREVIEW_PICTURE','DETAIL_PICTURE'])->Fetch();
                if($r){$picture=(int)($r['PREVIEW_PICTURE']?:$r['DETAIL_PICTURE']);$model=$picture>0;}
            }
        }
        $url=$picture>0?'https://luxsol.sk'.\CFile::GetPath($picture):'';
        return self::safeUrl($url)?$url:'';
    }
}
