<?php
declare(strict_types=1);
namespace Ficus\Next;
final class FinancialStatistics
{
    public function __construct(private AuthRepository $db,private StatisticsRead $read,private ?\Closure $clock=null) {}
    public function get(string $owner,array $query):array
    {
        PlantFields::keys($query,['period','from','to']);foreach($query as $v)if(!is_string($v)||strlen($v)>32)throw new HttpError(422,'invalid_query');
        return $this->read->snapshot(function()use($owner,$query):array{
            $zone=new \DateTimeZone($this->db->execute('SELECT timezone FROM user_settings WHERE user_id=?',[$owner])->fetchColumn()?:'UTC');
            [$from,$to]=CareRead::bounds($query,($this->clock?($this->clock)():new \DateTimeImmutable())->setTimezone($zone));
            $scope="publication_state='published' AND user_id=? AND deleted_at IS NULL AND is_wishlisted=0";
            $sales=$this->read->select('',"COUNT(*) count,COALESCE(SUM(sale_price),0.00) revenue,COALESCE(SUM(price),0.00) purchase,COALESCE(SUM(IF(price IS NOT NULL,COALESCE(sale_price,0.00)-price,0.00)),0.00) difference,COALESCE(SUM(price IS NULL),0) incomplete,COALESCE(SUM(sale_price IS NULL),0) missingSalePrice FROM plants WHERE $scope AND sold_at>=? AND sold_at<?",[$owner,$from,$to])[0];
            $all=($query===[]||($query['period']??null)==='all');
            $acq=$this->read->select('',"COUNT(*) acquiredCount,SUM(price) acquisitionCost,COALESCE(SUM(price IS NULL),0) missingAcquisitionPrice,COALESCE(SUM(acquired_at IS NULL),0) missingAcquisitionDate FROM plants WHERE $scope AND ((acquired_at>=? AND acquired_at<?)".($all?' OR acquired_at IS NULL':'').')',[$owner,$from,$to])[0];
            foreach(['count','incomplete','missingSalePrice']as $k)$sales[$k]=(int)$sales[$k];foreach(['acquiredCount','missingAcquisitionPrice','missingAcquisitionDate']as $k)$acq[$k]=(int)$acq[$k];
            $acq['missingAcquisitionDate']=(int)$this->read->select('',"COUNT(*) n FROM plants WHERE $scope AND acquired_at IS NULL",[$owner])[0]['n'];
            if($acq['acquiredCount']===0)$acq['acquisitionCost']='0.00';
            return [...$sales,...$acq,'from'=>$from,'to'=>$to,'incompleteData'=>$sales['incomplete']>0||$sales['missingSalePrice']>0||$acq['missingAcquisitionPrice']>0||$acq['missingAcquisitionDate']>0];
        });
    }
}
