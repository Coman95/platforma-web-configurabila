<?php

/**
 * BookingModule.php
 * Modul de programari (booking) per tenant.
 *
 * Prevenirea double-booking se face la nivel DB: coloana slot_id este UNIQUE
 * in tabela bookings, deci o a doua rezervare pe acelasi slot esueaza cu o
 * eroare de constrangere (prinsa si returnata ca 409 Conflict).
 */
class BookingModule
{
    /** @var PDO */
    private $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    /** Program implicit: Luni-Vineri 09:00-17:00, weekend inchis. */
    public static function defaultSchedule(): array
    {
        $week = [];
        foreach (['mon', 'tue', 'wed', 'thu', 'fri'] as $d) {
            $week[$d] = ['open' => true, 'start' => '09:00', 'end' => '17:00'];
        }
        $week['sat'] = ['open' => false];
        $week['sun'] = ['open' => false];
        return $week;
    }

    /** "HH:MM" -> minute de la miezul noptii. */
    private static function toMinutes(string $t): int
    {
        $parts = array_map('intval', explode(':', $t));
        return ($parts[0] ?? 0) * 60 + ($parts[1] ?? 0);
    }

    /** Minute -> "HH:MM". */
    private static function toHHMM(int $min): string
    {
        return sprintf('%02d:%02d', intdiv($min, 60), $min % 60);
    }

    /**
     * Genereaza sloturi pentru urmatoarele $days zile pe baza programului
     * saptamanal si a duratei unei programari. Se regenereaza la fiecare apel
     * (reflecta modificarile de program/durata), PASTRAND sloturile rezervate.
     *
     * @param array|null $schedule  ['mon'=>['open'=>true,'start'=>'09:00','end'=>'17:00'], ... 'sun'=>['open'=>false]]
     * @param int        $duration  durata unei programari in minute (ex: 30, 45, 60, 90)
     */
    public function ensureSlots(int $tenantId, ?array $schedule = null, int $duration = 60, int $days = 14): void
    {
        $schedule = $schedule ?: self::defaultSchedule();

        // Durata rezonabila: intre 15 min si 8 ore.
        $duration = max(15, min(480, $duration));

        // ISO: 1=Luni ... 7=Duminica
        $map = [1 => 'mon', 2 => 'tue', 3 => 'wed', 4 => 'thu', 5 => 'fri', 6 => 'sat', 7 => 'sun'];

        // Sterge sloturile viitoare NErezervate (ca sa aplicam noul program).
        $del = $this->pdo->prepare("
            DELETE FROM booking_slots
            WHERE tenant_id = :tenant
              AND date >= :today
              AND id NOT IN (SELECT slot_id FROM bookings WHERE slot_id IS NOT NULL)
        ");
        $del->execute([':tenant' => $tenantId, ':today' => date('Y-m-d')]);

        // Insereaza doar daca nu exista deja un slot pe acel tenant/data/ora.
        $ins = $this->pdo->prepare("
            INSERT INTO booking_slots (tenant_id, date, start_time, end_time, is_available)
            SELECT :tenant, :date, :start, :end, 1
            WHERE NOT EXISTS (
                SELECT 1 FROM booking_slots
                WHERE tenant_id = :tenant2 AND date = :date2 AND start_time = :start2
            )
        ");

        for ($d = 1; $d <= $days; $d++) {
            $ts   = strtotime("+$d day");
            $date = date('Y-m-d', $ts);
            $key  = $map[(int) date('N', $ts)];

            $day = $schedule[$key] ?? null;
            if (!$day || empty($day['open'])) {
                continue;
            }

            $from = self::toMinutes($day['start'] ?? '09:00');
            $to   = self::toMinutes($day['end'] ?? '17:00');
            if ($to <= $from) {
                continue;
            }

            // Genereaza sloturi din $duration in $duration minute.
            for ($t = $from; $t + $duration <= $to; $t += $duration) {
                $start = self::toHHMM($t);
                $end   = self::toHHMM($t + $duration);
                $ins->execute([
                    ':tenant'  => $tenantId,
                    ':date'    => $date,
                    ':start'   => $start,
                    ':end'     => $end,
                    ':tenant2' => $tenantId,
                    ':date2'   => $date,
                    ':start2'  => $start,
                ]);
            }
        }
    }

    /**
     * Returneaza sloturile inca disponibile (neavand rezervare) pentru un tenant,
     * doar din viitor.
     */
    public function availableSlots(int $tenantId): array
    {
        $stmt = $this->pdo->prepare("
            SELECT s.id, s.date, s.start_time, s.end_time
            FROM booking_slots s
            LEFT JOIN bookings b ON b.slot_id = s.id
            WHERE s.tenant_id = :tenant
              AND s.is_available = 1
              AND b.id IS NULL
              AND s.date >= :today
            ORDER BY s.date, s.start_time
        ");
        $stmt->execute([':tenant' => $tenantId, ':today' => date('Y-m-d')]);
        return $stmt->fetchAll();
    }

    /**
     * Returneaza sloturile viitoare grupate pe zile, cu informatii de
     * disponibilitate. Util pentru o selectie in 2 pasi (zi -> interval).
     *
     * Format: [ ['date'=>'2026-06-23', 'label'=>'Luni, 23 iun',
     *            'available_count'=>3,
     *            'slots'=>[ ['id'=>1,'start_time'=>'09:00','end_time'=>'10:00','available'=>true], ... ]
     *          ], ... ]
     */
    public function upcomingSlotsByDay(int $tenantId): array
    {
        $stmt = $this->pdo->prepare("
            SELECT s.id, s.date, s.start_time, s.end_time,
                   CASE WHEN b.id IS NULL THEN 1 ELSE 0 END AS available
            FROM booking_slots s
            LEFT JOIN bookings b ON b.slot_id = s.id
            WHERE s.tenant_id = :tenant
              AND s.is_available = 1
              AND s.date >= :today
            ORDER BY s.date, s.start_time
        ");
        $stmt->execute([':tenant' => $tenantId, ':today' => date('Y-m-d')]);

        $zile  = ['', 'Luni', 'Marti', 'Miercuri', 'Joi', 'Vineri', 'Sambata', 'Duminica'];
        $luni  = ['', 'ian', 'feb', 'mar', 'apr', 'mai', 'iun', 'iul', 'aug', 'sep', 'oct', 'noi', 'dec'];

        $days = [];
        foreach ($stmt->fetchAll() as $row) {
            $date = $row['date'];
            if (!isset($days[$date])) {
                $ts = strtotime($date);
                $days[$date] = [
                    'date'            => $date,
                    'label'           => $zile[(int) date('N', $ts)] . ', ' . (int) date('j', $ts) . ' ' . $luni[(int) date('n', $ts)],
                    'available_count' => 0,
                    'slots'           => [],
                ];
            }
            $available = (bool) $row['available'];
            if ($available) {
                $days[$date]['available_count']++;
            }
            $days[$date]['slots'][] = [
                'id'         => (int) $row['id'],
                'start_time' => $row['start_time'],
                'end_time'   => $row['end_time'],
                'available'  => $available,
            ];
        }

        return array_values($days);
    }

    /**
     * Creeaza o rezervare. Arunca o exceptie cu cod 409 daca slotul e deja luat.
     *
     * @return int id-ul rezervarii create
     */
    public function reserve(int $tenantId, int $slotId, string $name, string $email, string $phone = ''): int
    {
        // Verifica faptul ca slotul apartine tenant-ului si e disponibil.
        $stmt = $this->pdo->prepare("
            SELECT id FROM booking_slots
            WHERE id = :slot AND tenant_id = :tenant AND is_available = 1
        ");
        $stmt->execute([':slot' => $slotId, ':tenant' => $tenantId]);
        if (!$stmt->fetchColumn()) {
            throw new RuntimeException('Slot inexistent sau indisponibil.', 404);
        }

        try {
            $ins = $this->pdo->prepare("
                INSERT INTO bookings (tenant_id, slot_id, client_name, client_email, client_phone, status)
                VALUES (:tenant, :slot, :name, :email, :phone, 'confirmed')
            ");
            $ins->execute([
                ':tenant' => $tenantId,
                ':slot'   => $slotId,
                ':name'   => $name,
                ':email'  => $email,
                ':phone'  => $phone,
            ]);
            return (int) $this->pdo->lastInsertId();
        } catch (PDOException $e) {
            // Cod SQLite 23000 = incalcare UNIQUE (slot_id deja rezervat).
            if ($e->getCode() === '23000') {
                throw new RuntimeException('Slotul tocmai a fost rezervat de altcineva.', 409);
            }
            throw $e;
        }
    }
}
