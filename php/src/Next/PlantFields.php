<?php
declare(strict_types=1);
namespace Ficus\Next;
final class PlantFields
{
    public static function keys(array $input,array $allowed):void { if(array_diff(array_keys($input),$allowed))throw new HttpError(422,'unknown_field'); }
    private static function text(mixed $value,int $units,bool $empty=true):string
    {
        if(!is_string($value)||!mb_check_encoding($value,'UTF-8')||intdiv(strlen(mb_convert_encoding($value,'UTF-16LE','UTF-8')),2)>$units||(!$empty&&\Ficus\Rules::trim($value)===''))throw new HttpError(422,'invalid_text');return $value;
    }
    public static function encode(mixed $value):string{return json_encode($value,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);}
    public static function day(mixed $value):?string{if($value===null||$value==='')return null;if(!is_string($value))throw new HttpError(422,'invalid_date');return Validation::day($value);}
    public static function money(mixed $value):?string{if($value===null||$value==='')return null;if(!is_string($value))throw new HttpError(422,'decimal_string_required');return Validation::money($value);}
    public static function parsedPrice(?string $value):?string
    {
        if($value===null)return null;$normal=preg_replace('/\s/u','',trim($value));$normal=preg_replace('/₽$/u','',$normal);$normal=preg_replace('/,/', '.', $normal,1);
        if(!preg_match('/^\d+(?:\.\d{1,2})?$/D',$normal))return null;
        [$whole,$fraction]=array_pad(explode('.',$normal),2,'');$whole=ltrim($whole,'0');$whole=$whole===''?'0':$whole;
        try{return Validation::money($whole.($fraction===''?'':'.'.$fraction));}catch(HttpError){return null;}
    }
    /** One creation contract for immediate plants and unpublished photo drafts. */
    public static function creation(array $input):array
    {
        self::keys($input,['name','description','links','acquiredAt','price','isWishlisted','wateringSettings']);
        if(!isset($input['name'])||array_key_exists('isWishlisted',$input)&&!is_bool($input['isWishlisted']))throw new HttpError(422,'invalid_fields');
        $wish=$input['isWishlisted']??false;unset($input['isWishlisted']);
        return self::patch($input,$wish)+['is_wishlisted'=>(int)$wish];
    }
    public static function patch(array $input,bool $wish):array
    {
        self::keys($input,['name','description','links','acquiredAt','price','pinned','hidden','replanted','wateringSettings']);$fields=[];
        foreach($input as $key=>$value){
            switch($key){
                case 'name':if(!is_string($value)||mb_strlen($value)>255)throw new HttpError(422,'invalid_name');$fields['name']=self::text($value,510,false);if($wish)$fields['name']=\Ficus\Rules::trim($fields['name']);break;
                case 'description':$fields['description']=$value===null?null:self::text($value,10000);if($wish&&$fields['description']!==null)$fields['description']=\Ficus\Rules::trim($fields['description']);break;
                case 'links':
                    if(!is_array($value)||!array_is_list($value)||count($value)>30)throw new HttpError(422,'invalid_links');$links=[];
                    foreach($value as $link){self::text($link,2000,false);$link=trim($link);if(!preg_match('~^[a-z][a-z0-9+.-]*:~i',$link))$link='https://'.$link;
                        $parts=parse_url($link);if(!$parts||!in_array(strtolower($parts['scheme']??''),['http','https'],true)||!str_contains($parts['host']??'','.')||isset($parts['user'])||isset($parts['pass'])||preg_match('/[\x00-\x20\x7f]/',$link))throw new HttpError(422,'invalid_links');
                        $link=strtolower($parts['scheme']).'://'.strtolower($parts['host']).(isset($parts['port'])?':'.$parts['port']:'').($parts['path']??'/').(isset($parts['query'])?'?'.$parts['query']:'').(isset($parts['fragment'])?'#'.$parts['fragment']:'');$links[]=$link;
                    }$fields['links']=self::encode(array_values(array_unique($links)));break;
                case 'price':
                    if($wish){$raw=$value===null?null:\Ficus\Rules::trim(self::text($value,200));$fields['price_raw']=self::encode($raw);$fields['price']=self::parsedPrice($raw);}
                    else{$fields['price']=self::money($value);$fields['price_raw']=null;}break;
                case 'acquiredAt':$fields['acquired_at']=self::day($value);break;
                case 'pinned':case 'hidden':case 'replanted':if(!is_bool($value))throw new HttpError(422,'boolean_required');$fields[$key]=(int)$value;break;
                case 'wateringSettings':
                    if(!is_array($value)||array_is_list($value))throw new HttpError(422,'invalid_settings');
                    try{$fields['watering_settings']=self::encode(\Ficus\Rules::wateringSettings($value));}catch(\Ficus\ApiError){throw new HttpError(422,'invalid_settings');}break;
            }
        }
        return $fields;
    }
}
