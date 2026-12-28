<?php
declare(strict_types=1);

use Ficus\LocalFiles;
use Ficus\Next\{AuthRepository,CareProjection,Config,EventRepository,NoteRepository,Passwords,PlantRepository,UserRepository};

/** All records and artwork are invented and used only by the local demo initializer. */
final class SqlDemoData
{
    private const NAMES = [
        'Фикус эластика «Тинеке»','Хойя карноза Krimson Queen','Алоказия «Полли»','Филодендрон Brasil',
        'Антуриум кларинервиум','Монстера адансонии','Эхеверия «Лола»','Маммиллярия бокасана',
        'Пилея пеперомиевидная','Фикус лирата Bambino','Хойя Linearis','Алоказия махарани Grey Dragon',
        'Филодендрон Pink Princess','Антуриум кристаллинум Silver Blush','Монстера deliciosa Thai Constellation',
        'Рипсалис кассута','Замиокулькас Raven','Аспидистра «Млечный путь»','Крассула','Кактус',
        'Филодендрон меланохризум — укоренённый черенок с бархатистыми листьями',
    ];
    private readonly AuthRepository $db;
    private readonly PlantRepository $plants;
    private readonly EventRepository $events;
    private readonly CareProjection $projection;
    private readonly NoteRepository $notes;
    private readonly LocalFiles $photos;
    private readonly DateTimeImmutable $now;

    public function __construct(private readonly PDO $pdo, private readonly Config $config, private readonly string $directory)
    {
        $this->db = new AuthRepository($pdo);
        $this->plants = new PlantRepository($pdo);
        $this->events = new EventRepository($pdo);
        $this->projection = new CareProjection($this->db);
        $this->notes = new NoteRepository($pdo);
        $this->photos = new LocalFiles($directory.'/photos');
        $this->now = new DateTimeImmutable('now', new DateTimeZone('Europe/Moscow'));
    }

    public function seed(string $primaryPassword): void
    {
        $owner = $this->db->byEmail('local@example.invalid')['id'] ?? throw new RuntimeException('Demo owner missing');
        $second = 'demo_second';
        $secondEmail = 'second@example.invalid';
        $secondPassword = bin2hex(random_bytes(24));
        $this->pdo->beginTransaction();
        try {
            (new UserRepository($this->pdo))->create($second, $secondEmail);
            $this->db->defaults($second, $this->config);
            $this->db->execute("UPDATE users SET status='active',email_verified_at=UTC_TIMESTAMP(6),password_hash=? WHERE id=?",
                [(new Passwords())->hash($secondPassword), $second]);
            $this->db->execute('UPDATE user_settings SET timezone=? WHERE user_id IN (?,?)', ['Europe/Moscow', $owner, $second]);
            $offset = 0;
            foreach (['visible'=>70, 'hidden'=>5, 'wishlist'=>12, 'sold'=>8, 'trash'=>5, 'wishlistTrash'=>3] as $section=>$count) {
                for ($i = 0; $i < $count; $i++, $offset++) $this->plant($owner, $section, $offset, $i);
            }
            $this->plant($second, 'visible', 0, 0, 'Контрольный фикус второго аккаунта');
            $this->plant($second, 'visible', 1, 1, 'Сансевиерия Moonshine');
            $this->plant($second, 'wishlist', 2, 0, 'Пеперомия второго аккаунта');
            $this->pdo->commit();
        } catch (Throwable $error) {
            $this->pdo->rollBack();
            throw $error;
        }
        $contents = "Основной аккаунт\nlocal@example.invalid\nПароль: $primaryPassword\n\nВторой аккаунт\n$secondEmail\nПароль: $secondPassword\n";
        $credentials = fopen($this->directory.'/demo-login.txt', 'xb');
        if (!$credentials) throw new RuntimeException('Could not write private demo credentials');
        try {
            if (fwrite($credentials, $contents) !== strlen($contents)) throw new RuntimeException('Incomplete credentials file');
        } finally { fclose($credentials); }
        chmod($this->directory.'/demo-login.txt', 0600);
    }

    private function day(int $ago): string
    {
        return $this->now->modify(sprintf('-%d days', $ago))->format('Y-m-d');
    }

    private function plant(string $owner, string $section, int $index, int $position, ?string $name = null): void
    {
        $id = sprintf('demo_%s_%03d', $owner === 'demo_second' ? 'b' : 'a', $index);
        $name ??= self::NAMES[$index % count(self::NAMES)].($index < count(self::NAMES) ? '' : ' · экземпляр '.($index+1));
        $wish = in_array($section, ['wishlist', 'wishlistTrash'], true);
        $trash = in_array($section, ['trash', 'wishlistTrash'], true);
        $sold = $section === 'sold' || ($section === 'trash' && $position % 2 === 1);
        $price = [null, '0.00', '180.50', '540.00', '1270.25', '3250.00'][$index % 6];
        $salePrice = [null, '0.00', '199.00', '800.50', '1450.00', '4200.25'][$position % 6];
        $acquiredAge = $index % 3 === 0 ? 530 : 75 + ($index * 23) % 470;
        if($sold || $trash) $acquiredAge = max($acquiredAge, 36 + $position * 39);
        $acquired = $wish || $index % 11 === 0 ? null : $this->day($acquiredAge);
        $settings = $index < 6
            ? ['mode'=>'fixed', 'fixedIntervalDays'=>2]
            : [['mode'=>'smart'], ['mode'=>'fixed','fixedIntervalDays'=>7], ['mode'=>'off']][$index % 3];
        $description = match ($index % 5) {
            0 => null,
            1 => 'Молодое растение на западном окне.',
            2 => 'Растение постепенно наращивает новые листья. После пересадки стоит немного дальше от окна, получает рассеянный свет и привыкает к более рыхлому субстрату.',
            default => 'Проверить состояние листьев при следующем уходе.',
        };
        $this->plants->create($owner, $id, $name, $price, $acquired);
        $this->db->execute('UPDATE plants SET description=?,links=?,pinned=?,hidden=?,replanted=?,is_wishlisted=?,sold_at=?,sale_price=?,deleted_at=?,watering_settings=?,care_history_version=1 WHERE user_id=? AND id=?', [
            $description, json_encode($index % 4 === 1 ? ['https://example.invalid/plant-notes/'.$index] : [], JSON_THROW_ON_ERROR),
            (int)($section === 'visible' && $position % 17 === 0), (int)($section === 'hidden'),
            (int)($section === 'visible' && $position % 9 === 0), (int)$wish,
            $sold ? $this->day(12 + $position * 39) : null, $sold ? $salePrice : null,
            $trash ? $this->day(4 + $position).' 10:00:00' : null,
            $wish ? null : json_encode($settings, JSON_THROW_ON_ERROR), $owner, $id,
        ]);
        if (!$wish) $this->history($owner, $id, $index, $settings['mode'], $sold || $trash ? 20 + $position * 39 : 0, $acquired === null ? 510 : $acquiredAge);
        $noteCount = [0,1,3,7,0,2][$index % 6];
        for ($note = 0; $note < $noteCount; $note++) {
            $body = $note === 6
                ? str_repeat("Осмотрены листья, стебли и поверхность субстрата. Проверено положение горшка и освещение.\n", 12)
                : ['Появился новый лист.','Проверить опору при следующем осмотре.','Горшок переставлен ближе к рассеянному свету.'][$note % 3];
            $this->notes->create($owner, $id, 'demo_note_'.$note, trim($body), $note, [], $this->day(17-$note).'T12:00:00.000Z');
        }
        if ($index % 5 !== 4) $this->photo($owner, $id, $index);
    }

    private function history(string $owner, string $id, int $index, string $mode, int $minimumAge, int $acquiredAge): void
    {
        if ($index > 5 && $index % 11 === 0) return;
        $last = $index < 6 ? [6, 2, 1, 0, 4, 3][$index] : $index % 20;
        $oldest = min($acquiredAge, $index > 5 && $index % 7 === 0 && $minimumAge === 0 ? 24 : 510);
        $days = [];
        for ($ago = $last + $minimumAge, $step = 0; $ago <= $oldest; $step++) {
            $days[] = $ago;
            $ago += 6 + ($index % 9) + ($index % 2 === 0 ? 0 : $step % 8);
        }
        $days = array_reverse($days);
        foreach ($days as $n=>$ago) {
            $date = $this->day($ago);
            $this->events->create($owner, $id, 'water_'.$date, 'watering', $date);
            if ($n % 4 === 0) $this->events->create($owner, $id, 'feed_'.$date, 'fertilizing', $date);
            if ($mode !== 'off' && $ago > 0 && $ago <= 365 && $n % 3 === 0) {
                $condition = ['ready','slightlyMoist','wet'][($index+$n) % 3];
                $this->events->create($owner, $id, 'soil_'.$date, 'soilCheck', $date.'T16:30:00.000Z', ['condition'=>$condition,'wateringAt'=>$date]);
            }
            if ($mode !== 'off' && $ago >= 8 && $ago <= 85 && $n % 9 === 0) {
                $this->events->create($owner, $id, 'delay_'.$date, 'checkPostponed', $date.'T17:00:00.000Z', ['until'=>$this->day($ago-2),'wateringAt'=>$date]);
            }
        }
        $override = null;
        if ($index === 5 && $minimumAge === 0) {
            $cycle = $this->day($last);
            $at = $this->now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
            $until = $this->now->modify('+3 days')->format('Y-m-d');
            $this->events->create($owner, $id, 'delay_current', 'checkPostponed', $at, ['until'=>$until, 'wateringAt'=>$cycle]);
            $this->db->execute("UPDATE care_events SET event_day=? WHERE user_id=? AND plant_id=? AND id='delay_current'",
                [$this->day(0), $owner, $id]);
            $override = json_encode(['reason'=>'postponed', 'createdAt'=>$at, 'until'=>$until, 'wateringAt'=>$cycle], JSON_THROW_ON_ERROR);
        }
        $this->db->execute('UPDATE plants SET care_state=?,care_history_version=?,care_history_revision=?,watering_check_override=? WHERE user_id=? AND id=?', [
            json_encode($this->projection->build($owner, $id), JSON_THROW_ON_ERROR),
            $index % 19 === 18 ? 0 : 1, count($this->events->list($owner, $id)), $override, $owner, $id,
        ]);
    }

    private function photo(string $owner, string $id, int $index): void
    {
        [$width, $height] = [[780,1080],[1200,710],[540,540],[760,920],[1050,760]][$index % 5];
        $image = imagecreatetruecolor($width, $height);
        [$r,$g,$b] = [[227,212,190],[210,222,199],[208,222,227],[234,209,204],[223,216,237]][$index % 5];
        imagefill($image, 0, 0, imagecolorallocate($image,$r,$g,$b));
        $x = (int)round($width * (0.45 + ($index % 4) * .035));
        $bottom = (int)round($height * .80);
        $rim = (int)round($width * .20);
        imagefilledellipse($image, $x, $bottom+12, $rim*2, 26, imagecolorallocate($image,$r-28,$g-27,$b-23));
        $stem = imagecolorallocate($image,52,84,53);
        imagesetthickness($image, 5);
        for ($i = 0; $i < 9 + ($index % 4); $i++) {
            $dir = $i % 2 === 0 ? 1 : -1;
            $y = (int)round($height * (.66 - $i * .043));
            $leafX = $x + $dir * (int)round($width * (.12 + (($i+$index) % 5) * .022));
            $leafY = $y - (int)round($height*.075);
            imageline($image,$x,$bottom,$leafX,$leafY,$stem);
            $leaf = imagecolorallocate($image, 41+(($i+$index)*13)%70, 94+(($i+$index)*11)%60, 53+($i*7)%55);
            imagefilledellipse($image,$leafX,$leafY,(int)round($width*(.16+($index%3)*.035)),(int)round($height*.095),$leaf);
        }
        $pot = imagecolorallocate($image, 126+($index*7)%74, 84+($index*9)%68, 64+($index*5)%58);
        imagefilledpolygon($image, [$x-$rim,$bottom-90,$x+$rim,$bottom-90,$x+(int)($rim*.72),$bottom,$x-(int)($rim*.72),$bottom], $pot);
        imagefilledellipse($image,$x,$bottom-88,$rim*2,28,imagecolorallocate($image,104,75,60));
        ob_start();
        try {
            imagewebp($image, null, 86);
            $bytes = ob_get_contents();
        } finally { ob_end_clean(); }
        if (!is_string($bytes) || !$bytes) throw new RuntimeException('Synthetic image encoding failed');
        $staging = LocalFiles::prefix($owner,$id).'uploads/'.LocalFiles::uuid().'.webp';
        $keys = $this->photos->locked($owner, $id, function () use ($owner,$id,$staging,$bytes): array {
            $this->photos->accept($staging, $bytes, strlen($bytes));
            $keys = $this->photos->versions($owner, $id, $staging, strlen($bytes));
            $this->photos->metadata($owner, $id, $keys);
            unlink($this->photos->path($staging));
            return $keys;
        });
        $this->db->execute('UPDATE plants SET photo_key=?,photo_thumb_key=?,photo_generation=1 WHERE user_id=? AND id=?',
            [$keys['photoKey'],$keys['photoThumbKey'],$owner,$id]);
    }
}
