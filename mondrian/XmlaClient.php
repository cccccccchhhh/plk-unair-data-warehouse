<?php

namespace App\Services\Mondrian;

use DOMDocument;
use DOMXPath;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Klien XMLA untuk server OLAP Mondrian.
 *
 * Cara kerjanya: query MDX dibungkus dalam pesan XML (SOAP "Execute" sesuai standar XMLA),
 * dikirim ke servlet XMLA Mondrian (MONDRIAN_XMLA_URL di .env), lalu jawaban XML-nya
 * (sumbu kolom, sumbu baris, dan sel) diubah menjadi array PHP yang mudah dipakai grafik.
 */
class XmlaClient
{
    private string $url;
    private string $dataSource;
    private string $catalog;
    private int $timeout;
    private int $cacheSeconds;

    public function __construct()
    {
        $cfg = config('services.mondrian');
        $this->url = $cfg['xmla_url'];
        $this->dataSource = $cfg['datasource'];
        $this->catalog = $cfg['catalog'];
        $this->timeout = (int) $cfg['timeout'];
        $this->cacheSeconds = (int) $cfg['cache_seconds'];
    }

    /**
     * Menjalankan satu query MDX.
     *
     * @return array{columns: array<int, array{uname: string, caption: string}>,
     *               rows: array<int, array{uname: string, caption: string, level: string, depth: int, values: array<int, float|null>, formatted: array<int, string>}>}
     */
    public function execute(string $mdx): array
    {
        $run = fn () => $this->parse($this->post($this->envelope($mdx)));

        return $this->cacheSeconds > 0
            ? Cache::remember('mdx:' . md5($this->catalog . $mdx), $this->cacheSeconds, $run)
            : $run();
    }

    /** Pesan SOAP XMLA "Execute" berisi query MDX. */
    private function envelope(string $mdx): string
    {
        $e = fn (string $s) => htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');

        return '<?xml version="1.0" encoding="UTF-8"?>'
            . '<SOAP-ENV:Envelope xmlns:SOAP-ENV="http://schemas.xmlsoap.org/soap/envelope/">'
            . '<SOAP-ENV:Body><Execute xmlns="urn:schemas-microsoft-com:xml-analysis">'
            . '<Command><Statement>' . $e($mdx) . '</Statement></Command>'
            . '<Properties><PropertyList>'
            . '<DataSourceInfo>' . $e($this->dataSource) . '</DataSourceInfo>'
            . '<Catalog>' . $e($this->catalog) . '</Catalog>'
            . '<Format>Multidimensional</Format><AxisFormat>TupleFormat</AxisFormat>'
            . '</PropertyList></Properties>'
            . '</Execute></SOAP-ENV:Body></SOAP-ENV:Envelope>';
    }

    private function post(string $xml): string
    {
        try {
            $res = Http::withBody($xml, 'text/xml; charset=utf-8')
                ->withHeaders(['SOAPAction' => '"urn:schemas-microsoft-com:xml-analysis:Execute"'])
                ->timeout($this->timeout)
                ->post($this->url);
        } catch (\Throwable $e) {
            throw new RuntimeException('Server OLAP Mondrian tidak bisa dihubungi di ' . $this->url . '. Pastikan Tomcat di XAMPP sudah dinyalakan.', 0, $e);
        }

        $body = $res->body();
        if (str_contains($body, 'faultstring')) {
            preg_match('/<faultstring>(.*?)<\/faultstring>/s', $body, $m);
            throw new RuntimeException('Mondrian menolak query: ' . html_entity_decode($m[1] ?? 'tidak diketahui'));
        }
        if (! $res->successful()) {
            throw new RuntimeException('Server OLAP Mondrian membalas HTTP ' . $res->status() . '.');
        }

        return $body;
    }

    /** Mengubah jawaban XML (mddataset) menjadi kolom, baris, dan nilai sel. */
    private function parse(string $xml): array
    {
        $doc = new DOMDocument();
        $doc->loadXML($xml, LIBXML_NONET);
        $xp = new DOMXPath($doc);
        $text = fn ($node, string $tag) => trim((string) $xp->evaluate("string(*[local-name()='$tag'])", $node));

        $axis = function (string $name) use ($xp, $text) {
            $tuples = [];
            foreach ($xp->query("//*[local-name()='Axis'][@name='$name']/*[local-name()='Tuples']/*[local-name()='Tuple']") as $tuple) {
                $members = [];
                foreach ($xp->query("*[local-name()='Member']", $tuple) as $m) {
                    $members[] = [
                        'uname' => $text($m, 'UName'),
                        'caption' => $text($m, 'Caption'),
                        'level' => $text($m, 'LName'),
                        'depth' => (int) $text($m, 'LNum'),
                    ];
                }
                $tuples[] = $members;
            }

            return $tuples;
        };

        $colTuples = $axis('Axis0');
        $rowTuples = $axis('Axis1');

        $cells = [];
        foreach ($xp->query("//*[local-name()='CellData']/*[local-name()='Cell']") as $cell) {
            $ord = (int) $cell->getAttribute('CellOrdinal');
            $val = $text($cell, 'Value');
            $cells[$ord] = ['value' => $val === '' ? null : (float) $val, 'fmt' => $text($cell, 'FmtValue')];
        }

        $columns = array_map(fn ($t) => [
            'uname' => implode(' | ', array_column($t, 'uname')),
            'caption' => implode(' / ', array_column($t, 'caption')),
        ], $colTuples);

        $nCol = max(count($columns), 1);
        $rows = [];
        foreach ($rowTuples as $r => $t) {
            $last = end($t);
            $values = [];
            $formatted = [];
            for ($c = 0; $c < $nCol; $c++) {
                $cell = $cells[$r * $nCol + $c] ?? ['value' => null, 'fmt' => ''];
                $values[] = $cell['value'];
                $formatted[] = $cell['fmt'];
            }
            $rows[] = [
                'uname' => $last['uname'],
                'caption' => $last['caption'],
                'level' => $last['level'],
                'depth' => $last['depth'],
                'members' => $t,
                'values' => $values,
                'formatted' => $formatted,
            ];
        }

        // query tanpa sumbu baris (misalnya KPI): satu baris berisi semua sel
        if (! $rowTuples && $cells) {
            $rows[] = [
                'uname' => '', 'caption' => '', 'level' => '', 'depth' => 0,
                'values' => array_map(fn ($c) => $cells[$c]['value'] ?? null, range(0, $nCol - 1)),
                'formatted' => array_map(fn ($c) => $cells[$c]['fmt'] ?? '', range(0, $nCol - 1)),
            ];
        }

        return ['columns' => $columns, 'rows' => $rows];
    }
}
