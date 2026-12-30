<?php
declare(strict_types=1);
namespace Ficus\Next;
final class SettingsService
{
    public function __construct(private AuthRepository $db,private DomainMutations $mutations) {}
    public function get(string $owner):array
    {
        return (new SettingsRepository($this->db->pdo))->get($owner)??['timezone'=>'UTC','preferences'=>[],'revision'=>0];
    }
    public function patch(string $sid,string $route,string $key,array $input,?int $revision):array
    {
        PlantFields::keys($input,['timezone','preferences']);if(!$input)throw new HttpError(422,'empty_patch');
        if(isset($input['timezone'])&&(!is_string($input['timezone'])||!in_array($input['timezone'],\DateTimeZone::listIdentifiers(),true)))throw new HttpError(422,'invalid_timezone');
        if(array_key_exists('timezone',$input)&&$input['timezone']===null)throw new HttpError(422,'invalid_timezone');
        if(array_key_exists('preferences',$input)&&$input['preferences']===null)throw new HttpError(422,'invalid_preferences');
        $preferences=$input['preferences']??[];if(!is_array($preferences)||($preferences!==[]&&array_is_list($preferences)))throw new HttpError(422,'invalid_preferences');
        self::validatePreferences($preferences);
        return $this->mutations->run($sid,$route,$key,$input,$revision,function(string $owner)use($input,$preferences,$revision):array{
            $current=$this->get($owner);if($revision===null||(int)$current['revision']!==$revision)throw new HttpError(409,'revision_conflict');
            $merged=array_replace($current['preferences'],$preferences);$timezone=$input['timezone']??$current['timezone'];
            if((int)$current['revision']===0)(new SettingsRepository($this->db->pdo))->create($owner,$timezone,$merged);
            else $this->db->execute('UPDATE user_settings SET timezone=?,preferences=?,revision=revision+1 WHERE user_id=?',[$timezone,Validation::json($merged),$owner]);
            return ['data'=>['revision'=>(int)$current['revision']+1]];
        });
    }

    public static function validatePreferences(array $preferences):void
    {
        $allowed=[
            'plantsSortMode'=>['date','name','watering','check'],'wishlistSortMode'=>['date','name','watering'],
            'plantsSortDirection'=>['asc','desc'],'wishlistSortDirection'=>['asc','desc'],
            'plantsGridColumns'=>[2,3,4,5,8],'wishlistGridColumns'=>[2,3,4,5],'plantsMobileCompact'=>[true,false],
        ];
        PlantFields::keys($preferences,array_keys($allowed));foreach($preferences as $name=>$value)if(!in_array($value,$allowed[$name],true))throw new HttpError(422,'invalid_preference');
    }
}
