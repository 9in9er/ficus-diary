<?php
declare(strict_types=1);
namespace Ficus\Next;

/** Read-side metadata for the bounded operative projection. */
final class CareCardFields
{
    public static function forecast(array $plant, \DateTimeImmutable $now): array
    {
        $forecast = ReadOnlyForecast::calculate($plant, $now, true);
        $days = $forecast['daysUntilCheck'];
        return [
            'forecast' => $forecast,
            'nextCheck' => $days === null ? null : $now->modify(sprintf('%+d days', $days))->format('Y-m-d'),
            'wateringAt' => ReadOnlyForecast::cycle($plant['wateringLog'], $now),
        ];
    }

    public static function withReferences(\PDO $pdo, string $owner, array $plants): array
    {
        $references = [];
        foreach ($plants as $plant) {
            foreach (['watering' => 'wateringLog', 'fertilizing' => 'fertilizingLog', 'soilCheck' => 'soilCheckLog'] as $type => $field) {
                foreach ($plant[$field] as $entry) {
                    $at = $type === 'soilCheck' ? ($entry['checkedAt'] ?? null) : $entry;
                    if (ReadOnlyForecast::validWater($at)) $references[] = ['plant' => $plant['id'], 'type' => $type, 'at' => $at];
                }
            }
        }
        $events = [];
        if ($references) {
            $query = $pdo->prepare("SELECT e.plant_id,e.type,e.source_at,e.id,e.revision
                FROM JSON_TABLE(?, '$[*]' COLUMNS (
                    plant_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin PATH '$.plant',
                    event_type VARCHAR(24) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci PATH '$.type',
                    source_at VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin PATH '$.at'
                )) r JOIN care_events e
                ON e.user_id=? AND e.plant_id=r.plant_id AND e.type=r.event_type AND e.source_at=r.source_at
                WHERE e.deleted=0 ORDER BY e.id DESC");
            $query->execute([Validation::json($references), $owner]);
            foreach ($query as $row) {
                $events[$row['plant_id']][$row['type'].'|'.$row['source_at']] ??= [
                    'type' => $row['type'], 'at' => $row['source_at'], 'id' => $row['id'], 'revision' => (int)$row['revision'],
                ];
            }
        }
        return array_map(static fn(array $plant): array => $plant + ['careEntries' => array_values($events[$plant['id']] ?? [])], $plants);
    }
}
