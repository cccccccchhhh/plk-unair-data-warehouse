<?php

namespace App\Services\Mondrian;

use InvalidArgumentException;

/**
 * Penyusun query MDX untuk cube PLK UNAIR (berkas olap/plk_unair_olap.xml).
 *
 * Dashboard tidak pernah mengirim MDX mentah dari browser. Browser hanya mengirim "state"
 * (cube, measure, dimensi baris, jalur drill-down, filter), lalu kelas ini menyusun MDX-nya
 * dan menjalankannya lewat XmlaClient. Semua nama member dari browser divalidasi dulu.
 *
 * Operasi OLAP yang didukung:
 *  - drill-down : klik batang grafik -> tampil anak member itu (Tahun -> Kuartal -> Bulan -> Tanggal)
 *  - roll-up    : naik satu tingkat atau klik breadcrumb
 *  - slice      : satu member pada satu dimensi dipakai sebagai filter (klausa WHERE)
 *  - dice       : saringan di beberapa dimensi sekaligus (WHERE CrossJoin(...))
 */
class CubeQuery
{
    /**
     * group = dimensi yang boleh dipilih di "Kelompokkan berdasarkan" (sumbu grafik),
     * dims  = semua dimensi cube (sisanya muncul sebagai saringan bila berguna).
     */
    public const CUBES = [
        'kunjungan' => [
            'name' => 'Kunjungan', 'label' => 'Kunjungan',
            'measures' => ['Jumlah Hadir', 'Rata-rata Durasi Menit'],
            'kpi' => ['Jumlah Hadir', 'Rata-rata Durasi Menit', 'Total Durasi Menit'],
            'group' => ['waktu', 'dokter', 'penjaminan', 'usia'],
            'dims' => ['waktu', 'dokter', 'pasien', 'penjaminan', 'usia', 'jk'],
            'top' => 'dokter',
        ],
        'resep' => [
            'name' => 'Peresepan Obat', 'label' => 'Pengeluaran dan data obat',
            'measures' => ['Nilai Obat', 'Jumlah Obat', 'Jumlah Resep'],
            'kpi' => ['Nilai Obat', 'Jumlah Obat', 'Jumlah Resep'],
            'group' => ['waktu', 'dokter', 'obat'],
            'dims' => ['waktu', 'dokter', 'pasien', 'obat', 'penjaminan', 'status'],
            'top' => 'obat',
        ],
        'diagnosis' => [
            'name' => 'Diagnosis Penyakit', 'label' => 'Diagnosis penyakit',
            'measures' => ['Jumlah Kasus', 'Jumlah Dirujuk'],
            'kpi' => ['Jumlah Kasus', 'Jumlah Dirujuk'],
            'group' => ['diagnosis', 'waktu', 'dokter', 'usia'],
            'dims' => ['waktu', 'dokter', 'pasien', 'diagnosis', 'usia', 'jk'],
            'top' => 'diagnosis',
        ],
    ];

    /** Measure rata-rata: tidak boleh dijumlahkan, jadi tidak ditampilkan sebagai porsi. */
    public const NON_ADDITIVE = ['Rata-rata Durasi Menit'];

    /** hier = nama hierarchy di cube, levels = urutan level dari atas ke bawah (jalur drill-down). */

    public const DIMS = [
        'waktu'      => ['hier' => 'Waktu', 'label' => 'Waktu', 'levels' => ['Tahun', 'Kuartal', 'Bulan', 'Tanggal'], 'filter' => 'Tahun'],
        'dokter'     => ['hier' => 'Dokter', 'label' => 'Poli dan dokter', 'levels' => ['Poli', 'Dokter'], 'filter' => 'Poli'],
        'pasien'     => ['hier' => 'Pasien', 'label' => 'Kategori pasien dan status BPJS', 'levels' => ['Kategori Pasien', 'Status BPJS'], 'filter' => 'Kategori pasien'],
        'obat'       => ['hier' => 'Obat', 'label' => 'Satuan dan obat', 'levels' => ['Satuan', 'Obat'], 'filter' => null],
        'diagnosis'  => ['hier' => 'Diagnosis', 'label' => 'Kelompok penyakit dan diagnosis', 'levels' => ['Kelompok Penyakit', 'Diagnosis'], 'filter' => 'Kelompok penyakit'],
        'penjaminan' => ['hier' => 'Penjaminan', 'label' => 'Jenis penjaminan', 'levels' => ['Penjaminan'], 'filter' => 'Penjaminan'],
        'usia'       => ['hier' => 'Kelompok Usia', 'label' => 'Kelompok usia', 'levels' => ['Kelompok Usia'], 'filter' => 'Kelompok usia'],
        'jk'         => ['hier' => 'Jenis Kelamin', 'label' => 'Jenis kelamin', 'levels' => ['Jenis Kelamin'], 'filter' => 'Jenis kelamin'],
        'status'     => ['hier' => 'Status Pembayaran', 'label' => 'Status pembayaran', 'levels' => ['Status Pembayaran'], 'filter' => 'Status pembayaran'],
    ];

    public function __construct(private XmlaClient $xmla)
    {
    }

    /** Membersihkan state dari browser: hanya nilai yang dikenal yang diterima. */
    public function normalize(array $in): array
    {
        $cube = array_key_exists($in['cube'] ?? '', self::CUBES) ? $in['cube'] : 'kunjungan';
        $c = self::CUBES[$cube];
        $measure = in_array($in['measure'] ?? '', $c['measures'], true) ? $in['measure'] : $c['measures'][0];
        $rows = in_array($in['rows'] ?? '', $c['group'], true) ? $in['rows'] : $c['group'][0];
        $series = (string) ($in['series'] ?? '');   // "Bandingkan dengan" (pivot)
        if (! in_array($series, $c['dims'], true) || $series === $rows || ! self::DIMS[$series]['filter']) {
            $series = '';
        }
        $top = (int) ($in['top'] ?? 10);
        $top = in_array($top, [5, 10, 15], true) ? $top : 10;

        // jalur drill-down: tiap member harus anak dari member sebelumnya, dan tidak boleh melewati level terbawah
        $path = [];
        $hier = self::DIMS[$rows]['hier'];
        foreach (array_slice((array) ($in['path'] ?? []), 0, count(self::DIMS[$rows]['levels']) - 1) as $u) {
            $u = (string) $u;
            $parent = $path ? end($path) : '[' . $hier . ']';
            if (! $this->validMember($u, $hier) || ! str_starts_with($u, $parent . '.') || substr_count($u, '].[') !== count($path) + 1) {
                break;
            }
            $path[] = $u;
        }

        // filter (slice / dice): hanya member yang memang ada di daftar pilihan
        $filters = [];
        foreach ((array) ($in['filters'] ?? []) as $dim => $members) {
            if (! in_array($dim, $c['dims'], true) || ! self::DIMS[$dim]['filter']) {
                continue;
            }
            $allowed = array_column($this->members($cube, $dim), 'uname');
            $ok = array_values(array_intersect(array_map('strval', (array) $members), $allowed));
            if ($ok) {
                $filters[$dim] = $ok;
            }
        }

        // memilih satu member pada dimensi yang sedang dikelompokkan = langsung drill-down ke member itu
        // (supaya grafik tidak tinggal satu batang)
        if (count($filters[$rows] ?? []) === 1 && count(self::DIMS[$rows]['levels']) > 1) {
            if (! $path) {
                $path = $filters[$rows];
            }
            unset($filters[$rows]);
        }
        // dimensi satu level yang sedang dikelompokkan tidak perlu disaring lagi
        if (count(self::DIMS[$rows]['levels']) === 1) {
            unset($filters[$rows]);
        }
        // memilih satu member pada dimensi pembanding = slice biasa, pembandingnya tidak perlu lagi
        if ($series && count($filters[$series] ?? []) === 1) {
            $series = '';
        }

        return compact('cube', 'measure', 'rows', 'series', 'path', 'filters', 'top');
    }

    private function validMember(string $u, string $hier): bool
    {
        return (bool) preg_match('/^\[' . preg_quote($hier, '/') . '\](\.\[[^\[\]]{1,120}\]){1,4}$/u', $u);
    }

    /** Member tingkat teratas sebuah dimensi (untuk pilihan filter). */
    public function members(string $cube, string $dim): array
    {
        $d = self::DIMS[$dim];
        $c = self::CUBES[$cube];
        $mdx = sprintf('SELECT {[Measures].[%s]} ON COLUMNS, NON EMPTY {[%s].[%s].Members} ON ROWS FROM [%s]', $c['measures'][0], $d['hier'], $d['levels'][0], $c['name']);

        return array_map(fn ($r) => ['uname' => $r['uname'], 'caption' => $this->caption($r['caption'], $d['levels'][0])], $this->xmla->execute($mdx)['rows']);
    }

    /** Menjalankan semua query untuk satu tampilan dashboard. */
    public function run(array $s): array
    {
        $c = self::CUBES[$s['cube']];
        $rd = self::DIMS[$s['rows']];

        // pembanding yang isinya kurang dari dua tidak ada gunanya
        if ($s['series'] && $this->seriesSet($s, $s['series'])['count'] < 2) {
            $s['series'] = '';
        }

        // ---- drill-down otomatis: level yang isinya cuma satu member (misalnya data hanya ada di tahun 2026)
        //      langsung dilewati, karena grafik satu batang tidak bisa dipakai untuk membandingkan
        $auto = [];
        while (count($auto) < count($rd['levels']) - 1) {
            $probe = $this->explorer(array_merge($s, ['path' => $auto]));
            if (count($probe['res']['rows']) !== 1) {
                break;
            }
            $auto[] = $probe['res']['rows'][0]['uname'];
        }
        if (array_slice($s['path'], 0, count($auto)) !== $auto) {
            $s['path'] = $auto;
        }

        $depth = count($s['path']);
        $levelName = $rd['levels'][$depth];
        $drillable = $depth < count($rd['levels']) - 1;

        ['mdx' => $explorerMdx, 'res' => $res] = $this->explorer($s);

        $seriesLevel = $s['series'] ? $this->seriesSet($s, $s['series'])['level'] : '';
        $series = $s['series']
            ? array_map(fn ($col) => $this->caption(trim(explode('/', $col['caption'])[1] ?? $col['caption']), $seriesLevel), $res['columns'])
            : [$s['measure']];
        $rows = array_map(fn ($r) => [
            'uname' => $r['uname'],
            'caption' => $this->caption($r['caption'], $levelName),
            'values' => $r['values'],
            'formatted' => $r['formatted'],
        ], $res['rows']);

        return $this->finish($s, $c, $rd, $levelName, $drillable, count($auto), $explorerMdx, $series, $rows);
    }

    /** Sumbu baris: anak dari member terakhir di jalur drill-down, atau level teratas (dibatasi filter bila ada). */
    private function rowSet(array $s): string
    {
        $rd = self::DIMS[$s['rows']];
        if ($s['path']) {
            return '{' . end($s['path']) . '.Children}';
        }
        if (! empty($s['filters'][$s['rows']])) {
            return '{' . implode(', ', $s['filters'][$s['rows']]) . '}';
        }

        return sprintf('{[%s].[%s].Members}', $rd['hier'], $rd['levels'][0]);
    }

    /**
     * Pilihan saringan yang benar-benar berguna untuk tampilan sekarang.
     * Sebuah pilihan disembunyikan kalau hasilnya tinggal satu kelompok (grafik jadi satu batang)
     * atau tidak ada datanya; satu dimensi disembunyikan kalau pilihan bergunanya kurang dari dua.
     */
    public function filters(array $s): array
    {
        $c = self::CUBES[$s['cube']];
        $rowSet = $this->rowSet($s);
        $out = [];
        foreach ($c['dims'] as $dim) {
            $d = self::DIMS[$dim];
            if (! $d['filter'] || $dim === $s['rows'] || $dim === $s['series']) {
                continue;
            }
            $selected = $s['filters'][$dim] ?? [];
            $slicer = $this->slicer($s, [$dim, $s['rows']]);
            $mdx = sprintf("SELECT {[Measures].[%s]} ON COLUMNS,\n  NON EMPTY CrossJoin({[%s].[%s].Members}, %s) ON ROWS\nFROM [%s]%s",
                $c['measures'][0], $d['hier'], $d['levels'][0], $rowSet, $c['name'], $slicer ? "\nWHERE $slicer" : '');

            $groups = [];
            $captions = [];
            foreach ($this->xmla->execute($mdx)['rows'] as $r) {
                $first = $r['members'][0];
                $groups[$first['uname']] = ($groups[$first['uname']] ?? 0) + 1;
                $captions[$first['uname']] = $this->caption($first['caption'], $d['levels'][0]);
            }
            $members = [];
            foreach ($groups as $u => $n) {
                if ($n >= 2 || in_array($u, $selected, true)) {
                    $members[] = ['uname' => $u, 'caption' => $captions[$u]];
                }
            }
            if (count($members) >= 2 || $selected) {
                $out[$dim] = ['label' => $d['filter'], 'members' => $members];
            }
        }

        return $out;
    }

    /**
     * Anggota dimensi pembanding ("Bandingkan dengan").
     * Kalau level teratasnya cuma berisi satu member (misalnya Tahun = 2026 saja), otomatis turun ke
     * level berikutnya (Kuartal), supaya perbandingannya benar-benar terlihat.
     *
     * @return array{set: string, level: string, count: int}
     */
    private function seriesSet(array $s, string $dim): array
    {
        $c = self::CUBES[$s['cube']];
        $d = self::DIMS[$dim];
        $slicer = $this->slicer($s, [$dim, $s['rows']]);
        $set = sprintf('{[%s].[%s].Members}', $d['hier'], $d['levels'][0]);
        $level = 0;
        while (true) {
            $mdx = sprintf('SELECT {[Measures].[%s]} ON COLUMNS, NON EMPTY %s ON ROWS FROM [%s]%s', $c['measures'][0], $set, $c['name'], $slicer ? " WHERE $slicer" : '');
            $rows = $this->xmla->execute($mdx)['rows'];
            if (count($rows) === 1 && $level < count($d['levels']) - 1) {
                $set = '{' . $rows[0]['uname'] . '.Children}';
                $level++;
                continue;
            }

            return ['set' => $set, 'level' => $d['levels'][$level], 'count' => count($rows)];
        }
    }

    /** Dimensi yang bisa dipakai untuk "Bandingkan dengan" (minimal dua pembanding), beserta levelnya. */
    public function seriesOptions(array $s): array
    {
        $out = [];
        foreach (self::CUBES[$s['cube']]['dims'] as $dim) {
            if ($dim === $s['rows'] || ! self::DIMS[$dim]['filter'] || ! empty($s['filters'][$dim])) {
                continue;
            }
            $info = $this->seriesSet($s, $dim);
            if ($info['count'] >= 2) {
                $out[$dim] = $info['level'];
            }
        }

        return $out;
    }

    /** Query grafik utama (sumbu baris = dimensi yang dikelompokkan, kolom = measure). */
    private function explorer(array $s): array
    {
        $c = self::CUBES[$s['cube']];
        $rowSet = $this->rowSet($s);

        // ---- sumbu kolom: measure, atau measure dipecah per dimensi lain (pivot)
        $measure = sprintf('[Measures].[%s]', $s['measure']);
        if ($s['series']) {
            $seriesSet = $this->seriesSet($s, $s['series'])['set'];
            $cols = "NON EMPTY CrossJoin({{$measure}}, $seriesSet)";
        } else {
            $cols = "{{$measure}}";
        }

        $slicer = $this->slicer($s, [$s['rows'], $s['series']]);
        $mdx = "SELECT $cols ON COLUMNS,\n  NON EMPTY $rowSet ON ROWS\nFROM [{$c['name']}]" . ($slicer ? "\nWHERE $slicer" : '');

        return ['mdx' => $mdx, 'res' => $this->xmla->execute($mdx)];
    }

    /** Kartu ringkasan + peringkat, lalu menyusun jawaban untuk dashboard. */
    private function finish(array $s, array $c, array $rd, string $levelName, bool $drillable, int $locked, string $explorerMdx, array $series, array $rows): array
    {
        $measure = sprintf('[Measures].[%s]', $s['measure']);

        // ---- konteks drill-down ikut membatasi KPI dan peringkat
        $ctx = $s;
        if ($s['path']) {
            $ctx['filters'][$s['rows']] = [end($s['path'])];
        }

        $kpiMeasures = '{' . implode(', ', array_map(fn ($m) => "[Measures].[$m]", $c['kpi'])) . '}';
        $kpiSlicer = $this->slicer($ctx, []);
        $kpiMdx = "SELECT $kpiMeasures ON COLUMNS\nFROM [{$c['name']}]" . ($kpiSlicer ? "\nWHERE $kpiSlicer" : '');
        $kpiRes = $this->xmla->execute($kpiMdx);
        $kpi = [];
        foreach ($c['kpi'] as $i => $m) {
            $kpi[] = ['label' => $m, 'value' => $kpiRes['rows'][0]['values'][$i] ?? null, 'formatted' => $kpiRes['rows'][0]['formatted'][$i] ?? ''];
        }

        // ---- peringkat Top N pada level paling rinci dimensi utama cube
        $td = self::DIMS[$c['top']];
        $leaf = sprintf('[%s].[%s]', $td['hier'], end($td['levels']));
        $base = ! empty($ctx['filters'][$c['top']])
            ? 'Descendants({' . implode(', ', $ctx['filters'][$c['top']]) . "}, $leaf)"
            : "$leaf.Members";
        $topSlicer = $this->slicer($ctx, [$c['top']]);
        $topMdx = "SELECT {{$measure}} ON COLUMNS,\n  TopCount(Filter($base, NOT IsEmpty($measure)), {$s['top']}, $measure) ON ROWS\nFROM [{$c['name']}]" . ($topSlicer ? "\nWHERE $topSlicer" : '');
        $topRes = $this->xmla->execute($topMdx);

        return [
            'path' => $s['path'],
            'seriesDim' => $s['series'],
            'locked' => $locked,
            'additive' => ! in_array($s['measure'], self::NON_ADDITIVE, true),
            'level' => $levelName,
            'nextLevel' => $drillable ? $rd['levels'][count($s['path']) + 1] : null,
            'drillable' => $drillable,
            'breadcrumb' => array_map(fn ($u) => ['uname' => $u, 'caption' => $this->caption($this->lastSegment($u), $rd['levels'][max(0, substr_count($u, '].[') - 1)])], $s['path']),
            'series' => $series,
            'rows' => $rows,
            'kpi' => $kpi,
            'top' => [
                'label' => end($td['levels']),
                'rows' => array_map(fn ($r) => ['caption' => $r['caption'], 'value' => $r['values'][0], 'formatted' => $r['formatted'][0]], $topRes['rows']),
            ],
            'operations' => $this->operations($s),
            'mdx' => ['Grafik utama' => $explorerMdx, 'Kartu ringkasan' => $kpiMdx, 'Peringkat' => $topMdx],
        ];
    }

    /** Klausa WHERE: satu member = slice, beberapa member/dimensi = dice (CrossJoin). */
    private function slicer(array $s, array $exclude): string
    {
        $sets = [];
        foreach ($s['filters'] as $dim => $members) {
            if (! in_array($dim, $exclude, true) && $members) {
                $sets[] = '{' . implode(', ', $members) . '}';
            }
        }
        if (! $sets) {
            return '';
        }
        if (count($sets) === 1 && substr_count($sets[0], '], [') === 0 && ! str_contains($sets[0], '], [')) {
            return '(' . trim($sets[0], '{}') . ')';
        }
        $expr = array_shift($sets);
        foreach ($sets as $set) {
            $expr = "CrossJoin($expr, $set)";
        }

        return $expr;
    }

    /** Penjelasan operasi OLAP yang sedang aktif, untuk ditampilkan di dashboard. */
    private function operations(array $s): array
    {
        $ops = [];
        $rd = self::DIMS[$s['rows']];
        if ($s['path']) {
            $ops[] = ['op' => 'Drill-down', 'text' => $rd['label'] . ': ' . implode(' > ', array_map(
                fn ($u) => $this->caption($this->lastSegment($u), $rd['levels'][substr_count($u, '].[') - 1]), $s['path']))];
        }
        $n = array_sum(array_map('count', $s['filters']));
        if ($n === 1) {
            $dim = array_key_first($s['filters']);
            $ops[] = ['op' => 'Slice', 'text' => self::DIMS[$dim]['filter'] . ' = ' . $this->lastSegment($s['filters'][$dim][0])];
        } elseif ($n > 1) {
            $ops[] = ['op' => 'Dice', 'text' => implode('; ', array_map(
                fn ($dim) => self::DIMS[$dim]['filter'] . ' = ' . implode(', ', array_map(fn ($u) => $this->lastSegment($u), $s['filters'][$dim])),
                array_keys($s['filters'])))];
        }
        if ($s['series']) {
            $ops[] = ['op' => 'Pivot', 'text' => 'dibandingkan per ' . strtolower(self::DIMS[$s['series']]['label'])];
        }

        return $ops;
    }

    private function lastSegment(string $u): string
    {
        preg_match('/\[([^\[\]]*)\]$/', $u, $m);

        return $m[1] ?? $u;
    }

    private function caption(string $caption, string $level): string
    {
        return $level === 'Kuartal' && ctype_digit($caption) ? 'Kuartal ' . $caption : $caption;
    }
}
