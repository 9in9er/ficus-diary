<?php
declare(strict_types=1);
namespace Ficus\Next;
final class PlantService
{
    public function __construct(private PlantRepository $plants) {}
    public function cards(string $owner,array $query): array
    {
        if (array_diff(array_keys($query),['limit','offset','search','state','sort'])) throw new HttpError(422,'unknown_query');
        foreach (['limit','offset'] as $key) if (isset($query[$key]) && (!is_string($query[$key]) || !ctype_digit($query[$key]))) throw new HttpError(422,'invalid_page');
        foreach (['search','state','sort'] as $key) if (isset($query[$key]) && !is_string($query[$key])) throw new HttpError(422,'invalid_query');
        return $this->plants->cards($owner,(int)($query['limit']??50),(int)($query['offset']??0),$query['search']??'',$query['state']??'active',$query['sort']??'name');
    }
}
