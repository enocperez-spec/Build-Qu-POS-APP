<?php
declare(strict_types=1);
require_once __DIR__ . '/../WebApp/api/QuBoxService.php';
function qbExpect(bool $value, string $message): void { if (!$value) throw new RuntimeException($message); }
function qbFixtureRow(string $store, string $device, string $type, string $seen = '', string $version = '3.6.952-6459'): array {
    return ['Store ID'=>$store, 'Store Name'=>"Store $store", 'Terminal ID'=>$device, 'Terminal Type'=>$type, 'Current Version'=>$version, 'Last Seen Online'=>$seen];
}
$snapshots = [
 ['id'=>1,'uploadedAt'=>'2026-12-13T15:00:00-05:00','rows'=>[
   qbFixtureRow('4000','q4','QuBox','2026-12-13T14:00:00-05:00'),
 ]],
 ['id'=>2,'uploadedAt'=>'2026-12-14T15:00:00-05:00','rows'=>[
   qbFixtureRow('2406','q1','QuBox','2026-12-14T14:00:00-05:00'),
   qbFixtureRow('2406','q1','QuBox','2026-12-14T14:00:00-05:00'),
   qbFixtureRow('3000','q3','QuBox','2026-12-11T10:00:00-05:00'),
   qbFixtureRow('4000','p4','POS','2026-12-14T14:00:00-05:00','3.5.232.6451'),
   qbFixtureRow('5000','p5','POS','2026-12-14T14:00:00-05:00','3.5.232.6451'),
   qbFixtureRow('6000','q6','QuBox','2026-12-14T14:00:00-05:00'),
   qbFixtureRow('7000','q7','QuBox','',''),
 ]],
];
$metadata = [
 '2406'=>['storeName'=>'Store 2406','brands'=>["Auntie Anne's",'Cinnabon'],'status'=>'Live'],
 '3000'=>['storeName'=>'Store 3000','brands'=>["Moe's"],'status'=>'Live'],
 '4000'=>['storeName'=>'Store 4000','brands'=>['Carvel'],'status'=>'Live'],
 '5000'=>['storeName'=>'Store 5000','brands'=>["Auntie Anne's"],'status'=>'Live'],
 '6000'=>['storeName'=>'Store 6000','brands'=>['Jamba'],'status'=>'Not Operational'],
];
$raw=[];
foreach ($metadata as $id=>$m) $raw[]=['Id'=>(string)$id,'Store Number'=>(string)$id==='2406'?'100325':"FZ-$id",'Reporting Name'=>$m['storeName'],'Brands'=>implode(' / ',$m['brands']),'Status'=>$m['status']];
$model=DeviceHealthService::buildFixtureModel($snapshots,$metadata);
$result=QuBoxService::fromModel($model,$raw,new DateTimeImmutable('2026-12-14T16:00:00-05:00'));
qbExpect($result['summary']['total']===6,'Distinct and expected QuBoxes must total six.');
qbExpect($result['summary']['live']===2 && $result['summary']['notOperational']===4,'Recent, stale, missing and unknown communication must reconcile.');
qbExpect($result['summary']['uptimePercent']===33.33,'Availability must use fleet totals.');
$rows=array_column($result['rows'],null,'key');
$q=reset($result['rows']);
$store2406=array_values(array_filter($result['rows'],fn($r)=>$r['quStoreId']==='2406'))[0];
qbExpect($store2406['storeNumber']==='100325','Franchise store number must remain separate.');
qbExpect($store2406['terminalsUrl']==='https://admin.qubeyond.com/configuration/stores/2406/terminals','Link must use internal Id, not Store Number.');
$unmapped=array_values(array_filter($result['rows'],fn($r)=>$r['quStoreId']===''))[0];
qbExpect($unmapped['terminalsUrl']===null,'Unverified IDs must never produce guessed links.');
$closed=array_values(array_filter($result['rows'],fn($r)=>$r['quStoreId']==='6000'))[0];
qbExpect($closed['status']==='Live' && $closed['storeStatus']==='Not Operational','Store status and device health must remain independent.');
$brands=array_column($result['brands'],null,'brand');
qbExpect($brands["Auntie Anne's"]['total']===2 && $brands['Cinnabon']['total']===1,'Co-brand membership must be included without duplicating the fleet.');
qbExpect($result['inferredCount']===1 && $result['unmappedCount']===1,'Missing expected devices and missing IDs must be disclosed.');
qbExpect(!$result['stale'],'Recent snapshots must be recognized.');
$old=QuBoxService::fromModel($model,$raw,new DateTimeImmutable('2026-12-18T16:00:00-05:00'));
qbExpect($old['stale'] && $old['summary']['live']===0,'Old snapshots must not masquerade as current live data.');
$empty=QuBoxService::fromModel(['stores'=>[],'snapshots'=>[]],[],new DateTimeImmutable('2026-12-14T16:00:00-05:00'));
qbExpect($empty['summary']['uptimePercent']===null && $empty['stale'],'Empty datasets must have no invented availability.');
$defaults=Database::defaultRolePermissions();
foreach(Database::roles() as $role) qbExpect(isset($defaults[$role][Database::SECTION_QUBOX]),'QuBox permissions must be registered for each role.');
echo "QuBox calculation, identity, co-brand, freshness, and permission tests passed.\n";
