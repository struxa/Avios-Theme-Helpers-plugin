<?php

declare(strict_types=1);

namespace AviosThemeHelpersPlugin;

use PDO;

/**
 * Curated off-peak Business fares for the next N calendar days (BA peak/off-peak plugin).
 */
final class OffPeakDealPicks
{
    /**
     * @var list<array{iata: string, haul: string, tag: string}>
     */
    private const CANDIDATES = [
        ['iata' => 'EDI', 'haul' => 'short', 'tag' => 'Europe'],
        ['iata' => 'AMS', 'haul' => 'short', 'tag' => 'Europe'],
        ['iata' => 'BCN', 'haul' => 'short', 'tag' => 'Europe'],
        ['iata' => 'ATH', 'haul' => 'medium', 'tag' => 'Mediterranean'],
        ['iata' => 'JFK', 'haul' => 'long', 'tag' => 'USA'],
        ['iata' => 'BOS', 'haul' => 'long', 'tag' => 'USA'],
        ['iata' => 'DXB', 'haul' => 'long', 'tag' => 'Middle East'],
        ['iata' => 'BKK', 'haul' => 'long', 'tag' => 'Asia'],
        ['iata' => 'SIN', 'haul' => 'long', 'tag' => 'Asia'],
    ];

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @return list<array{
     *   destination: string,
     *   iata: string,
     *   avios: int,
     *   gbp: ?float,
     *   href: string,
     *   haul: string,
     *   tag: string,
     *   label: string
     * }>
     */
    public function picks(int $limit = 3, int $windowDays = 14): array
    {
        $limit = max(1, min(20, $limit));
        $windowDays = max(1, min(60, $windowDays));

        if ($this->offPeakDaysAhead($windowDays) < 1) {
            return [];
        }

        $all = [];
        foreach (self::CANDIDATES as $c) {
            $fare = $this->businessOffPeakFare($c['iata']);
            if ($fare === null) {
                continue;
            }
            $href = $this->destinationHref($c['iata']) ?? '/tools/how-many-avios';
            $gbp = $fare['gbp'];
            $all[] = [
                'destination' => $fare['destination'],
                'iata'        => $c['iata'],
                'avios'       => $fare['avios'],
                'gbp'         => $gbp,
                'href'        => $href,
                'haul'        => $c['haul'],
                'tag'         => $c['tag'],
                'label'       => $this->formatLabel($fare['destination'], $fare['avios'], $gbp),
            ];
        }

        return $this->selectDiverse($all, $limit);
    }

    /**
     * One long-haul Business off-peak fare for the topbar (cheapest among long-haul candidates).
     *
     * @return array{
     *   destination: string,
     *   iata: string,
     *   avios: int,
     *   gbp: ?float,
     *   href: string,
     *   haul: string,
     *   tag: string,
     *   label: string,
     *   topbar_line: string
     * }|null
     */
    public function longHaulPick(int $windowDays = 14): ?array
    {
        if ($this->offPeakDaysAhead($windowDays) < 1) {
            return null;
        }

        $long = [];
        foreach (self::CANDIDATES as $c) {
            if ($c['haul'] !== 'long') {
                continue;
            }
            $fare = $this->businessOffPeakFare($c['iata']);
            if ($fare === null) {
                continue;
            }
            $gbp = $fare['gbp'];
            $long[] = [
                'destination' => $fare['destination'],
                'iata'        => $c['iata'],
                'avios'       => $fare['avios'],
                'gbp'         => $gbp,
                'href'        => $this->destinationHref($c['iata']) ?? '/tools/how-many-avios',
                'haul'        => $c['haul'],
                'tag'         => $c['tag'],
                'label'       => $this->formatLabel($fare['destination'], $fare['avios'], $gbp),
                'topbar_line' => $this->formatTopbarLine($fare['destination'], $c['iata'], $fare['avios'], $gbp),
            ];
        }

        if ($long === []) {
            return null;
        }

        usort($long, static fn (array $a, array $b): int => ($a['avios'] ?? 0) <=> ($b['avios'] ?? 0));

        return $long[0];
    }

    public function offPeakDaysAhead(int $windowDays = 14): int
    {
        if (!$this->tableExists('bap_days')) {
            return 0;
        }
        $start = (new \DateTimeImmutable('today'))->format('Y-m-d');
        $end = (new \DateTimeImmutable('today'))->modify('+' . ($windowDays - 1) . ' days')->format('Y-m-d');
        try {
            $stmt = $this->pdo->prepare(
                "SELECT COUNT(*) FROM bap_days WHERE date >= ? AND date <= ? AND season = 'Off-peak'"
            );
            $stmt->execute([$start, $end]);

            return (int) $stmt->fetchColumn();
        } catch (\PDOException) {
            return 0;
        }
    }

    /**
     * @param list<array{destination: string, iata: string, avios: int, gbp: ?float, href: string, haul: string, tag: string, label: string}> $all
     *
     * @return list<array{destination: string, iata: string, avios: int, gbp: ?float, href: string, haul: string, tag: string, label: string}>
     */
    private function selectDiverse(array $all, int $limit): array
    {
        /** @var array<string, list<array<string, mixed>>> $byHaul */
        $byHaul = ['short' => [], 'medium' => [], 'long' => []];
        foreach ($all as $row) {
            $h = (string) ($row['haul'] ?? 'long');
            if (!isset($byHaul[$h])) {
                $byHaul[$h] = [];
            }
            $byHaul[$h][] = $row;
        }

        $out = [];
        foreach (['short', 'medium', 'long'] as $haul) {
            if (count($out) >= $limit || $byHaul[$haul] === []) {
                continue;
            }
            $out[] = $byHaul[$haul][0];
        }

        foreach ($all as $row) {
            if (count($out) >= $limit) {
                break;
            }
            $seen = false;
            foreach ($out as $o) {
                if (($o['iata'] ?? '') === ($row['iata'] ?? '')) {
                    $seen = true;
                    break;
                }
            }
            if (!$seen) {
                $out[] = $row;
            }
        }

        return $out;
    }

    /**
     * @return array{destination: string, avios: int, gbp: ?float}|null
     */
    private function businessOffPeakFare(string $iata): ?array
    {
        if (!$this->tableExists('hma_fares')) {
            return null;
        }
        $iata = strtoupper(trim($iata));
        try {
            $stmt = $this->pdo->prepare(
                "SELECT destination, avios_amount, gbp_amount
                   FROM hma_fares
                  WHERE iata = ? AND cabin = 'Business' AND season = 'Off-peak'
                  LIMIT 1"
            );
            $stmt->execute([$iata]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (\PDOException) {
            return null;
        }
        if ($row === false) {
            return null;
        }

        return [
            'destination' => (string) ($row['destination'] ?? $iata),
            'avios'       => (int) ($row['avios_amount'] ?? 0),
            'gbp'         => $row['gbp_amount'] !== null ? (float) $row['gbp_amount'] : null,
        ];
    }

    private function destinationHref(string $iata): ?string
    {
        $iata = strtoupper(trim($iata));
        if (strlen($iata) !== 3) {
            return null;
        }
        try {
            $stmt = $this->pdo->prepare(
                'SELECT e.slug
                   FROM cms_content_entries e
                  INNER JOIN cms_content_types t ON t.id = e.content_type_id AND t.slug = ?
                  INNER JOIN cms_content_fields f ON f.content_type_id = t.id AND f.field_key = ?
                  INNER JOIN cms_content_entry_values v ON v.content_entry_id = e.id AND v.field_id = f.id
                  WHERE e.status = ?
                    AND UPPER(TRIM(v.value_longtext)) = ?
                  LIMIT 1'
            );
            $stmt->execute(['destinations', 'iata', 'published', $iata]);
            $slug = $stmt->fetchColumn();
        } catch (\PDOException) {
            return null;
        }
        $slug = is_string($slug) ? trim($slug) : '';

        return $slug !== '' ? '/destinations/' . $slug : null;
    }

    private function formatLabel(string $destination, int $avios, ?float $gbp): string
    {
        $s = $destination . ' from ' . number_format($avios) . ' Avios';
        if ($gbp !== null && $gbp > 0) {
            $s .= ' + £' . number_format($gbp, 2, '.', ',');
        }

        return $s;
    }

    private function formatTopbarLine(string $destination, string $iata, int $avios, ?float $gbp): string
    {
        $s = 'Fly to ' . $destination . ' (' . strtoupper($iata) . ') in Business Class for '
            . number_format($avios) . ' Avios';
        if ($gbp !== null && $gbp > 0) {
            $s .= ' + £' . number_format($gbp, 2, '.', ',');
        }

        return $s;
    }

    private function tableExists(string $table): bool
    {
        if (!in_array($table, ['bap_days', 'hma_fares'], true)) {
            return false;
        }
        try {
            $this->pdo->query('SELECT 1 FROM ' . $table . ' LIMIT 1');

            return true;
        } catch (\PDOException) {
            return false;
        }
    }
}
