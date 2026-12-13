<?php
require_once 'db.php';

$mesaj = null;
$mesajTipi = 'success';
$aktifDrawer = null;
$aktifTab = $_POST['aktif_tab'] ?? ($_GET['tab'] ?? 'performans');

function h(mixed $val): string {
    return htmlspecialchars((string)($val ?? ''), ENT_QUOTES, 'UTF-8');
}

function mevcutTablolariGetir(PDO $pdo): array {
    return $pdo->query("
        SELECT table_name
        FROM information_schema.tables
        WHERE table_schema = 'public' AND table_type = 'BASE TABLE'
        ORDER BY table_name
    ")->fetchAll(PDO::FETCH_COLUMN);
}

function tabloBul(array $tablolar, array $anahtarKelimeler): ?string {
    foreach ($anahtarKelimeler as $kelime) {
        foreach ($tablolar as $t) {
            if (mb_stripos($t, $kelime, 0, 'UTF-8') !== false) {
                return $t;
            }
        }
    }
    return null;
}

function tabloSutunlariGetir(PDO $pdo, string $tabloAdi): array {
    $stmt = $pdo->prepare("
        SELECT column_name, data_type, is_nullable, column_default, is_identity
        FROM information_schema.columns
        WHERE table_schema = 'public' AND table_name = :tablo
        ORDER BY ordinal_position
    ");
    $stmt->execute([':tablo' => $tabloAdi]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function otomatikDegerUretiyorMu(array $sutun): bool {
    return $sutun['column_default'] !== null || ($sutun['is_identity'] ?? 'NO') === 'YES';
}

function pgArrayCoz(string $pgArray): array {
    $ic = trim($pgArray, '{}');
    if ($ic === '') return [];
    return array_map(fn($s) => trim($s, '" '), explode(',', $ic));
}

function tabloPkKolonlariGetir(PDO $pdo, string $tabloAdi, array $sutunlar): array {
    $stmt = $pdo->prepare("
        SELECT ARRAY(
            SELECT a.attname
            FROM unnest(c.conkey) WITH ORDINALITY AS k(attnum, ord)
            JOIN pg_attribute a ON a.attrelid = c.conrelid AND a.attnum = k.attnum
            ORDER BY k.ord
        )::text
        FROM pg_constraint c
        JOIN pg_class cl ON c.conrelid = cl.oid
        WHERE c.contype = 'p' AND cl.relname = :tablo
        LIMIT 1
    ");
    $stmt->execute([':tablo' => $tabloAdi]);
    $raw = $stmt->fetchColumn();
    if ($raw) {
        $cols = pgArrayCoz((string)$raw);
        if (!empty($cols)) return $cols;
    }
    return isset($sutunlar[0]['column_name']) ? [$sutunlar[0]['column_name']] : ['id'];
}

function tabloFkHaritasiGetir(PDO $pdo, string $tabloAdi): array {
    $stmt = $pdo->prepare("
        SELECT
            ARRAY(
                SELECT a.attname
                FROM unnest(c.conkey) WITH ORDINALITY AS k(attnum, ord)
                JOIN pg_attribute a ON a.attrelid = c.conrelid AND a.attnum = k.attnum
                ORDER BY k.ord
            )::text AS yerel_kolonlar,
            fcl.relname AS hedef_tablo
        FROM pg_constraint c
        JOIN pg_class cl ON c.conrelid = cl.oid
        JOIN pg_class fcl ON c.confrelid = fcl.oid
        WHERE c.contype = 'f' AND cl.relname = :tablo
    ");
    $stmt->execute([':tablo' => $tabloAdi]);
    $harita = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $yerel = pgArrayCoz($row['yerel_kolonlar']);
        if (count($yerel) === 1) {
            $harita[$yerel[0]] = ['tablo' => $row['hedef_tablo']];
        }
    }
    return $harita;
}

function tabloCheckSecenekleriGetir(PDO $pdo, string $tabloAdi): array {
    $stmt = $pdo->prepare("
        SELECT pg_get_constraintdef(c.oid) AS tanim
        FROM pg_constraint c
        JOIN pg_class cl ON c.conrelid = cl.oid
        WHERE c.contype = 'c' AND cl.relname = :tablo
    ");
    $stmt->execute([':tablo' => $tabloAdi]);
    $secenekler = [];
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $tanim) {
        if (preg_match('/\(\(?([a-zA-Z0-9_]+)\)?\s*(?:=|IN)\s*(?:ANY\s*\(ARRAY\[|\()(.*?)(?:\]\)|(?:\)))/u', $tanim, $m)) {
            $kolon = $m[1];
            if (preg_match_all("/'([^']+)'/u", $m[2], $vals) && !empty($vals[1])) {
                $secenekler[$kolon] = $vals[1];
            }
        }
    }
    return $secenekler;
}

function tabloMetaHazirla(PDO $pdo, ?string $tabloAdi): ?array {
    if (!$tabloAdi) return null;
    $sutunlar = tabloSutunlariGetir($pdo, $tabloAdi);
    $pkKolonlari = tabloPkKolonlariGetir($pdo, $tabloAdi, $sutunlar);
    return [
        'tablo' => $tabloAdi,
        'sutunlar' => $sutunlar,
        'sutun_adlari' => array_column($sutunlar, 'column_name'),
        'pk' => $pkKolonlari[0] ?? 'id',
        'pk_kolonlari' => $pkKolonlari,
        'fks' => tabloFkHaritasiGetir($pdo, $tabloAdi),
        'checks' => tabloCheckSecenekleriGetir($pdo, $tabloAdi)
    ];
}

function sutunEtiketi(string $col): string {
    $harita = [
        'oyuncu_no' => 'Futbolcu',
        'mac_no' => 'Karşılaşma',
        'takim_no' => 'Kulüp',
        'hakem_no' => 'Hakem',
        'gol' => 'Gol',
        'gol_sayisi' => 'Gol',
        'atilan_gol' => 'Gol',
        'asist' => 'Asist',
        'asist_sayisi' => 'Asist',
        'sari_kart_sayisi' => 'Sarı Kart',
        'kirmizi_kart_sayisi' => 'Kırmızı Kart',
        'oynanan_dakika' => 'Süre (Dk)',
        'sure' => 'Süre (Dk)',
        'dakika' => 'Dakika',
        'sut' => 'Şut',
        'isabetli_sut' => 'İsabetli Şut',
        'pas_yuzdesi' => 'Pas (%)',
        'kurtaris' => 'Kurtarış',
        'kart_tipi' => 'Ceza Türü',
        'kart_turu' => 'Ceza Türü',
        'ceza_turu' => 'Ceza Türü',
        'ceza_tipi' => 'Ceza Türü',
        'mac_cezasi' => 'Men (Maç)',
        'ceza_mac_sayisi' => 'Men (Maç)',
        'kac_mac_men_cezasi' => 'Men (Maç)',
        'para_cezasi' => 'Para Cezası (€)',
        'sebep' => 'Gerekçe',
        'neden' => 'Gerekçe',
        'aciklama' => 'Açıklama',
        'ceza_tarihi' => 'Ceza Tarihi',
        'baslangic_tarihi' => 'Başlangıç',
        'bitis_tarihi' => 'Bitiş / Dönüş',
        'sakatlik_turu' => 'Sakatlık Türü'
    ];
    return $harita[$col] ?? mb_convert_case(str_replace('_', ' ', $col), MB_CASE_TITLE, 'UTF-8');
}

$tumTablolar     = mevcutTablolariGetir($pdo);
$istatistikTablo = in_array('Istatistikler', $tumTablolar, true) ? 'Istatistikler' : tabloBul($tumTablolar, ['Istatistik', 'Performans']);
$cezaTablo       = in_array('Cezalar', $tumTablolar, true) ? 'Cezalar' : tabloBul($tumTablolar, ['Ceza', 'Kart']);
$sakatlikTablo   = in_array('Sakatliklar', $tumTablolar, true) ? 'Sakatliklar' : tabloBul($tumTablolar, ['Sakatlik', 'Sakat']);

$oyuncuSutunlar    = tabloSutunlariGetir($pdo, 'Oyuncular');
$oyuncuSutunAdlari = array_column($oyuncuSutunlar, 'column_name');
$oyuncuPkKolonlari = tabloPkKolonlariGetir($pdo, 'Oyuncular', $oyuncuSutunlar);
$oyuncuPkKolonu    = $oyuncuPkKolonlari[0] ?? 'oyuncu_no';
$adKolonu          = in_array('adi', $oyuncuSutunAdlari, true) ? 'adi' : 'ad';
$soyadKolonu       = in_array('soyadi', $oyuncuSutunAdlari, true) ? 'soyadi' : 'soyad';
$formaKolonu       = in_array('forma_no', $oyuncuSutunAdlari, true) ? 'forma_no' : (in_array('forma_numarasi', $oyuncuSutunAdlari, true) ? 'forma_numarasi' : null);

$macSutunlar    = tabloSutunlariGetir($pdo, 'Maclar');
$macSutunAdlari = array_column($macSutunlar, 'column_name');
$macPkKolonlari = tabloPkKolonlariGetir($pdo, 'Maclar', $macSutunlar);
$macPkKolonu    = $macPkKolonlari[0] ?? 'mac_no';
$macFks         = tabloFkHaritasiGetir($pdo, 'Maclar');

$takimFkKolonlari = [];
foreach ($macFks as $kol => $info) {
    if ($info['tablo'] === 'Takimlar') $takimFkKolonlari[] = $kol;
}
$evTakimKolonu  = $takimFkKolonlari[0] ?? 'ev_sahibi_takim_no';
$depTakimKolonu = $takimFkKolonlari[1] ?? 'deplasman_takim_no';
$macTarihKolonu = in_array('tarih', $macSutunAdlari, true) ? 'tarih' : 'mac_tarihi';

$istMeta   = tabloMetaHazirla($pdo, $istatistikTablo);
$cezaMeta  = tabloMetaHazirla($pdo, $cezaTablo);
$sakatMeta = tabloMetaHazirla($pdo, $sakatlikTablo);

function oyuncuAktifSakatlikBul(PDO $pdo, ?array $sakatMeta, int $oyuncuId, ?string $kontrolTarihi): ?array {
    if (!$sakatMeta || $oyuncuId <= 0) {
        return null;
    }

    $stmt = $pdo->prepare('SELECT * FROM "' . $sakatMeta['tablo'] . '" WHERE oyuncu_no = :oyuncu_no ORDER BY baslangic_tarihi DESC');
    $stmt->execute([':oyuncu_no' => $oyuncuId]);
    $kayitlar = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $referansTarih = $kontrolTarihi ?: date('Y-m-d');

    foreach ($kayitlar as $k) {
        $baslangic = $k['baslangic_tarihi'] ?? null;
        $bitis     = $k['bitis_tarihi'] ?? null;

        $basladiMi = ($baslangic === null || $baslangic === '' || $baslangic <= $referansTarih);
        $suruyorMu = ($bitis === null || $bitis === '' || $bitis >= $referansTarih);

        if ($basladiMi && $suruyorMu) {
            return $k;
        }
    }

    return null;
}

// FORM İŞLEMLERİ
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $islem = $_POST['islem'] ?? '';

    $eklemeHaritasi = [
        'istatistik_ekle' => ['meta' => $istMeta,   'tab' => 'performans', 'drawer' => 'yeniIstatistikPaneli', 'basari' => 'Maç / oyuncu istatistik kaydı eklendi.'],
        'ceza_ekle'       => ['meta' => $cezaMeta,  'tab' => 'ceza',       'drawer' => 'yeniCezaPaneli',       'basari' => 'Disiplin / kart cezası kaydı oluşturuldu.'],
        'sakatlik_ekle'   => ['meta' => $sakatMeta, 'tab' => 'sakatlik',   'drawer' => 'yeniSakatlikPaneli',   'basari' => 'Sakatlık kaydı sisteme işlendi.']
    ];

    $guncellemeHaritasi = [
        'istatistik_guncelle' => ['meta' => $istMeta,   'tab' => 'performans', 'basari' => 'İstatistik kaydı güncellendi.'],
        'ceza_guncelle'       => ['meta' => $cezaMeta,  'tab' => 'ceza',       'basari' => 'Ceza kaydı güncellendi.'],
        'sakatlik_guncelle'   => ['meta' => $sakatMeta, 'tab' => 'sakatlik',   'basari' => 'Sakatlık durumu güncellendi.']
    ];

    $silmeHaritasi = [
        'istatistik_sil' => ['meta' => $istMeta,   'tab' => 'performans', 'basari' => 'İstatistik kaydı silindi.'],
        'ceza_sil'       => ['meta' => $cezaMeta,  'tab' => 'ceza',       'basari' => 'Ceza kaydı kaldırıldı.'],
        'sakatlik_sil'   => ['meta' => $sakatMeta, 'tab' => 'sakatlik',   'basari' => 'Sakatlık kaydı silindi.']
    ];

    if (isset($eklemeHaritasi[$islem])) $aktifTab = $eklemeHaritasi[$islem]['tab'];
    elseif (isset($guncellemeHaritasi[$islem])) $aktifTab = $guncellemeHaritasi[$islem]['tab'];
    elseif (isset($silmeHaritasi[$islem])) $aktifTab = $silmeHaritasi[$islem]['tab'];

    try {
        if (($islem === 'istatistik_ekle' || $islem === 'istatistik_guncelle') && !empty($_POST['oyuncu_no'])) {
            if ($islem === 'istatistik_ekle') $aktifDrawer = 'yeniIstatistikPaneli';

            $kontrolOyuncuId = (int)$_POST['oyuncu_no'];
            $kontrolMacTarihi = null;

            if (!empty($_POST['mac_no']) && in_array($macTarihKolonu, $macSutunAdlari, true)) {
                $mStmt = $pdo->prepare('SELECT "' . $macTarihKolonu . '" FROM "Maclar" WHERE "' . $macPkKolonu . '" = :m');
                $mStmt->execute([':m' => (int)$_POST['mac_no']]);
                $kontrolMacTarihi = $mStmt->fetchColumn() ?: null;
            }

            $aktifSakatlik = oyuncuAktifSakatlikBul($pdo, $sakatMeta, $kontrolOyuncuId, $kontrolMacTarihi);
            if ($aktifSakatlik !== null) {
                $turBilgi = !empty($aktifSakatlik['sakatlik_turu']) ? ' (' . $aktifSakatlik['sakatlik_turu'] . ')' : '';
                $bitisBilgi = !empty($aktifSakatlik['bitis_tarihi']) ? ' • Tahmini dönüş: ' . $aktifSakatlik['bitis_tarihi'] : '';
                throw new RuntimeException("İş Kuralı İhlali: Seçilen futbolcunun aktif sakatlığı{$turBilgi}{$bitisBilgi} bulunduğu için gol veya istatistik kaydedilemez.");
            }
        }

        if (isset($eklemeHaritasi[$islem]) && $eklemeHaritasi[$islem]['meta'] !== null) {
            $aktifDrawer = $eklemeHaritasi[$islem]['drawer'];
            $meta = $eklemeHaritasi[$islem]['meta'];
            $tablo = $meta['tablo'];
            $pk = $meta['pk'];

            $kolonlar = [];
            $paramlar = [];
            $degerler = [];

            foreach ($meta['sutunlar'] as $sutun) {
                $col = $sutun['column_name'];
                $tip = $sutun['data_type'];
                $bosOlabilir = ($sutun['is_nullable'] === 'YES');

                if ($col === $pk && !isset($meta['fks'][$col])) {
                    if (!otomatikDegerUretiyorMu($sutun)) {
                        $yeniId = (int)$pdo->query('SELECT COALESCE(MAX("' . $pk . '"), 0) + 1 FROM "' . $tablo . '"')->fetchColumn();
                        $kolonlar[] = '"' . $col . '"';
                        $paramlar[] = ':' . $col;
                        $degerler[':' . $col] = [$yeniId, PDO::PARAM_INT];
                    }
                    continue;
                }

                $hamDeger = $_POST[$col] ?? null;
                if ($hamDeger === '' || $hamDeger === null) {
                    if ($bosOlabilir) {
                        $kolonlar[] = '"' . $col . '"';
                        $paramlar[] = ':' . $col;
                        $degerler[':' . $col] = [null, PDO::PARAM_NULL];
                    }
                    continue;
                }

                $kolonlar[] = '"' . $col . '"';
                $paramlar[] = ':' . $col;
                if ($tip === 'boolean') {
                    $degerler[':' . $col] = [filter_var($hamDeger, FILTER_VALIDATE_BOOLEAN), PDO::PARAM_BOOL];
                } elseif (in_array($tip, ['integer', 'bigint', 'smallint'], true)) {
                    $degerler[':' . $col] = [(int)$hamDeger, PDO::PARAM_INT];
                } else {
                    $degerler[':' . $col] = [trim((string)$hamDeger), PDO::PARAM_STR];
                }
            }

            $sql = 'INSERT INTO "' . $tablo . '" (' . implode(', ', $kolonlar) . ') VALUES (' . implode(', ', $paramlar) . ')';
            $stmt = $pdo->prepare($sql);
            foreach ($degerler as $k => [$v, $t]) {
                $stmt->bindValue($k, $v, $t);
            }
            $stmt->execute();

            $mesaj = $eklemeHaritasi[$islem]['basari'];
            $aktifDrawer = null;
        } elseif (isset($guncellemeHaritasi[$islem]) && $guncellemeHaritasi[$islem]['meta'] !== null) {
            $meta = $guncellemeHaritasi[$islem]['meta'];
            $pkVeri = json_decode((string)($_POST['kayit_pk'] ?? '{}'), true);

            if (is_array($pkVeri) && !empty($pkVeri)) {
                $setParcalar = [];
                $degerler = [];

                foreach ($meta['sutunlar'] as $sutun) {
                    $col = $sutun['column_name'];
                    if ($col === $meta['pk'] && !isset($meta['fks'][$col])) continue;

                    $tip = $sutun['data_type'];
                    $bosOlabilir = ($sutun['is_nullable'] === 'YES');
                    $hamDeger = $_POST[$col] ?? null;

                    if ($hamDeger === '' || $hamDeger === null) {
                        if ($bosOlabilir) {
                            $setParcalar[] = '"' . $col . '" = :' . $col;
                            $degerler[':' . $col] = [null, PDO::PARAM_NULL];
                        }
                        continue;
                    }

                    $setParcalar[] = '"' . $col . '" = :' . $col;
                    if ($tip === 'boolean') {
                        $degerler[':' . $col] = [filter_var($hamDeger, FILTER_VALIDATE_BOOLEAN), PDO::PARAM_BOOL];
                    } elseif (in_array($tip, ['integer', 'bigint', 'smallint'], true)) {
                        $degerler[':' . $col] = [(int)$hamDeger, PDO::PARAM_INT];
                    } else {
                        $degerler[':' . $col] = [trim((string)$hamDeger), PDO::PARAM_STR];
                    }
                }

                $whereParcalar = [];
                foreach ($meta['pk_kolonlari'] as $idx => $pkKol) {
                    if (array_key_exists($pkKol, $pkVeri)) {
                        $pName = ':pk_' . $idx;
                        $whereParcalar[] = '"' . $pkKol . '" = ' . $pName;
                        $degerler[$pName] = [$pkVeri[$pkKol], is_int($pkVeri[$pkKol]) ? PDO::PARAM_INT : PDO::PARAM_STR];
                    }
                }

                if (!empty($setParcalar) && !empty($whereParcalar)) {
                    $sql = 'UPDATE "' . $meta['tablo'] . '" SET ' . implode(', ', $setParcalar) . ' WHERE ' . implode(' AND ', $whereParcalar);
                    $stmt = $pdo->prepare($sql);
                    foreach ($degerler as $k => [$v, $t]) {
                        $stmt->bindValue($k, $v, $t);
                    }
                    $stmt->execute();
                    $mesaj = $guncellemeHaritasi[$islem]['basari'];
                }
            }
        } elseif (isset($silmeHaritasi[$islem]) && $silmeHaritasi[$islem]['meta'] !== null) {
            $meta = $silmeHaritasi[$islem]['meta'];
            $pkVeri = json_decode((string)($_POST['kayit_pk'] ?? '{}'), true);

            if (is_array($pkVeri) && !empty($pkVeri)) {
                $whereParcalari = [];
                $params = [];
                foreach ($meta['pk_kolonlari'] as $idx => $pkKol) {
                    if (array_key_exists($pkKol, $pkVeri)) {
                        $paramAdi = ':pk_' . $idx;
                        $whereParcalari[] = '"' . $pkKol . '" = ' . $paramAdi;
                        $params[$paramAdi] = $pkVeri[$pkKol];
                    }
                }
                if (!empty($whereParcalari)) {
                    $pdo->prepare('DELETE FROM "' . $meta['tablo'] . '" WHERE ' . implode(' AND ', $whereParcalari))
                        ->execute($params);
                    $mesaj = $silmeHaritasi[$islem]['basari'];
                }
            }
        }
    } catch (Throwable $e) {
        $mesajTipi = 'danger';
        $msg = $e->getMessage();
        if (str_contains($msg, 'ERROR:')) {
            $parca = explode('ERROR:', $msg, 2)[1];
            $satirlar = explode(chr(10), trim($parca));
            $anaHata = trim(explode('CONTEXT:', $satirlar[0], 2)[0]);
            $detay = '';
            foreach ($satirlar as $s) {
                if (str_contains($s, 'DETAIL:')) {
                    $detay = ' (' . trim(explode('DETAIL:', $s, 2)[1]) . ')';
                    break;
                }
            }
            $mesaj = h($anaHata . $detay);
        } else {
            $mesaj = h($msg);
        }
    }
}

// REFERANS VERİLERİ
$takimlar = $pdo->query('SELECT takim_no, adi FROM "Takimlar" ORDER BY adi ASC')->fetchAll(PDO::FETCH_ASSOC);

$oyuncular = $pdo->query('
    SELECT o.*, t.adi AS takim_adi
    FROM "Oyuncular" o
    LEFT JOIN "Takimlar" t ON o.takim_no = t.takim_no
    ORDER BY t.adi ASC, o."' . $adKolonu . '" ASC
')->fetchAll(PDO::FETCH_ASSOC);

$aktifSakatOyuncular = [];
$bugun = date('Y-m-d');
if ($sakatMeta) {
    foreach ($pdo->query('SELECT * FROM "' . $sakatMeta['tablo'] . '" ORDER BY baslangic_tarihi DESC')->fetchAll(PDO::FETCH_ASSOC) as $sk) {
        $oId = (int)$sk['oyuncu_no'];
        $bas = $sk['baslangic_tarihi'] ?? null;
        $bit = $sk['bitis_tarihi'] ?? null;
        if (($bas === null || $bas <= $bugun) && ($bit === null || $bit === '' || $bit >= $bugun)) {
            $aktifSakatOyuncular[$oId] = $sk['sakatlik_turu'] ?? 'Sakat';
        }
    }
}

$oyuncuHaritasi = [];
foreach ($oyuncular as $o) {
    $id = (int)$o[$oyuncuPkKolonu];
    $tamAd = trim(($o[$adKolonu] ?? '') . ' ' . ($o[$soyadKolonu] ?? ''));
    if ($tamAd === '') $tamAd = 'Oyuncu #' . $id;
    $oyuncuHaritasi[$id] = [
        'tam_ad' => $tamAd,
        'forma' => $formaKolonu ? ($o[$formaKolonu] ?? $id) : $id,
        'takim_no' => $o['takim_no'] ?? null,
        'takim_adi' => $o['takim_adi'] ?? 'Kulüpsüz',
        'sakat_turu' => $aktifSakatOyuncular[$id] ?? null
    ];
}

$macHaritasi = [];
$macListesi = $pdo->query('
    SELECT m.*, t1.adi AS ev_adi, t2.adi AS dep_adi
    FROM "Maclar" m
    LEFT JOIN "Takimlar" t1 ON m."' . $evTakimKolonu . '" = t1.takim_no
    LEFT JOIN "Takimlar" t2 ON m."' . $depTakimKolonu . '" = t2.takim_no
    ORDER BY m."' . $macPkKolonu . '" DESC
')->fetchAll(PDO::FETCH_ASSOC);

foreach ($macListesi as $m) {
    $mId = (int)$m[$macPkKolonu];
    $tarihStr = !empty($m[$macTarihKolonu]) ? ' • ' . $m[$macTarihKolonu] : '';
    $macHaritasi[$mId] = ($m['ev_adi'] ?? 'Ev Sahibi') . ' vs ' . ($m['dep_adi'] ?? 'Deplasman') . $tarihStr;
}

$hakemHaritasi = [];
$hakemTablo = in_array('Hakemler', $tumTablolar, true) ? 'Hakemler' : tabloBul($tumTablolar, ['Hakem']);
if ($hakemTablo) {
    $hSutunlar = tabloSutunlariGetir($pdo, $hakemTablo);
    $hAdlar = array_column($hSutunlar, 'column_name');
    $hPk = tabloPkKolonlariGetir($pdo, $hakemTablo, $hSutunlar)[0] ?? 'hakem_no';
    $hAd = in_array('adi', $hAdlar, true) ? 'adi' : 'ad';
    $hSoyad = in_array('soyadi', $hAdlar, true) ? 'soyadi' : 'soyad';
    foreach ($pdo->query('SELECT * FROM "' . $hakemTablo . '" ORDER BY "' . $hPk . '" ASC')->fetchAll(PDO::FETCH_ASSOC) as $hk) {
        $hakemHaritasi[(int)$hk[$hPk]] = trim(($hk[$hAd] ?? '') . ' ' . ($hk[$hSoyad] ?? ''));
    }
}

$istatistikKayitlari = $istMeta ? $pdo->query('SELECT * FROM "' . $istMeta['tablo'] . '" ORDER BY "' . $istMeta['pk'] . '" DESC')->fetchAll(PDO::FETCH_ASSOC) : [];
$cezaKayitlari       = $cezaMeta ? $pdo->query('SELECT * FROM "' . $cezaMeta['tablo'] . '" ORDER BY "' . $cezaMeta['pk'] . '" DESC')->fetchAll(PDO::FETCH_ASSOC) : [];
$sakatlikKayitlari   = $sakatMeta ? $pdo->query('SELECT * FROM "' . $sakatMeta['tablo'] . '" ORDER BY "' . $sakatMeta['pk'] . '" DESC')->fetchAll(PDO::FETCH_ASSOC) : [];

$seciliTakim = isset($_GET['takim_no']) && $_GET['takim_no'] !== '' ? (int)$_GET['takim_no'] : null;

function kayitTakimUygunMu(array $kayit, ?int $seciliTakim, array $oyuncuHaritasi): bool {
    if ($seciliTakim === null) return true;
    if (isset($kayit['takim_no']) && (int)$kayit['takim_no'] === $seciliTakim) return true;
    if (isset($kayit['oyuncu_no']) && isset($oyuncuHaritasi[(int)$kayit['oyuncu_no']])) {
        return (int)$oyuncuHaritasi[(int)$kayit['oyuncu_no']]['takim_no'] === $seciliTakim;
    }
    return false;
}

$istatistikKayitlari = array_values(array_filter($istatistikKayitlari, fn($k) => kayitTakimUygunMu($k, $seciliTakim, $oyuncuHaritasi)));
$cezaKayitlari       = array_values(array_filter($cezaKayitlari, fn($k) => kayitTakimUygunMu($k, $seciliTakim, $oyuncuHaritasi)));
$sakatlikKayitlari   = array_values(array_filter($sakatlikKayitlari, fn($k) => kayitTakimUygunMu($k, $seciliTakim, $oyuncuHaritasi)));

// GOL KRALLIĞI VE CHART.JS VERİSİ
$golKolonu = null;
$asistKolonu = null;
if ($istMeta) {
    foreach ($istMeta['sutun_adlari'] as $col) {
        if ($golKolonu === null && mb_stripos($col, 'gol', 0, 'UTF-8') !== false) $golKolonu = $col;
        if ($asistKolonu === null && mb_stripos($col, 'asist', 0, 'UTF-8') !== false) $asistKolonu = $col;
    }
}

$toplamGol = 0;
$golKralligi = [];
foreach ($istatistikKayitlari as $ist) {
    $g = $golKolonu ? (int)($ist[$golKolonu] ?? 0) : 0;
    $a = $asistKolonu ? (int)($ist[$asistKolonu] ?? 0) : 0;
    $toplamGol += $g;
    if (isset($ist['oyuncu_no'])) {
        $oId = (int)$ist['oyuncu_no'];
        if (!isset($golKralligi[$oId])) {
            $golKralligi[$oId] = ['oyuncu_no' => $oId, 'gol' => 0, 'asist' => 0];
        }
        $golKralligi[$oId]['gol'] += $g;
        $golKralligi[$oId]['asist'] += $a;
    }
}
usort($golKralligi, fn($x, $y) => ($y['gol'] <=> $x['gol']) ?: ($y['asist'] <=> $x['asist']));

$chartPayload = ['labels' => [], 'goller' => [], 'asistler' => []];
foreach (array_slice($golKralligi, 0, 6) as $item) {
    $chartPayload['labels'][] = $oyuncuHaritasi[$item['oyuncu_no']]['tam_ad'] ?? ('Oyuncu #' . $item['oyuncu_no']);
    $chartPayload['goller'][] = $item['gol'];
    $chartPayload['asistler'][] = $item['asist'];
}

function satirPkJson(array $satir, array $pkKolonlari): string {
    $pkObj = [];
    foreach ($pkKolonlari as $kol) {
        if (array_key_exists($kol, $satir)) {
            $pkObj[$kol] = $satir[$kol];
        }
    }
    return (string)json_encode($pkObj, JSON_UNESCAPED_UNICODE);
}

function dinamikFormAlaniRender(
    array $sutun,
    array $meta,
    array $oyuncular,
    string $oyuncuPkKolonu,
    string $adKolonu,
    string $soyadKolonu,
    ?string $formaKolonu,
    array $macHaritasi,
    array $takimlar,
    array $hakemHaritasi,
    array $aktifSakatOyuncular = [],
    bool $sakatUyarisiGoster = false,
    string $idOnEki = ''
): void {
    $col = $sutun['column_name'];
    $tip = $sutun['data_type'];
    $zorunlu = ($sutun['is_nullable'] === 'NO' && !otomatikDegerUretiyorMu($sutun)) ? 'required' : '';
    $fkBilgi = $meta['fks'][$col] ?? null;
    $checkSecenekler = $meta['checks'][$col] ?? null;
    $idAttr = $idOnEki !== '' ? ' id="' . h($idOnEki . $col) . '"' : '';
    ?>
    <div class="col-md-3">
        <label class="form-label"><?= h(sutunEtiketi($col)) ?></label>
        <?php if ($col === 'oyuncu_no' || ($fkBilgi && $fkBilgi['tablo'] === 'Oyuncular')): ?>
            <select name="<?= h($col) ?>"<?= $idAttr ?> class="form-select" <?= $zorunlu ?>>
                <?php if (!$zorunlu): ?><option value="">-- Futbolcu Seçilmedi --</option><?php endif; ?>
                <?php foreach ($oyuncular as $o):
                    $oId = (int)$o[$oyuncuPkKolonu];
                    $tamAd = trim(($o[$adKolonu] ?? '') . ' ' . ($o[$soyadKolonu] ?? ''));
                    $forma = $formaKolonu ? '#' . ($o[$formaKolonu] ?? $oId) . ' ' : '';
                    $sakatEtiket = ($sakatUyarisiGoster && isset($aktifSakatOyuncular[$oId]))
                        ? ' [SAKAT: ' . $aktifSakatOyuncular[$oId] . ']'
                        : '';
                ?>
                    <option value="<?= $oId ?>">
                        <?= h($forma . $tamAd . ' (' . ($o['takim_adi'] ?? 'Kulüpsüz') . ')' . $sakatEtiket) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        <?php elseif ($col === 'mac_no' || ($fkBilgi && $fkBilgi['tablo'] === 'Maclar')): ?>
            <select name="<?= h($col) ?>"<?= $idAttr ?> class="form-select" <?= $zorunlu ?>>
                <?php if (!$zorunlu): ?><option value="">-- Maç Seçilmedi --</option><?php endif; ?>
                <?php foreach ($macHaritasi as $mId => $mEtiket): ?>
                    <option value="<?= $mId ?>"><?= h($mEtiket) ?></option>
                <?php endforeach; ?>
            </select>
        <?php elseif ($col === 'takim_no' || ($fkBilgi && $fkBilgi['tablo'] === 'Takimlar')): ?>
            <select name="<?= h($col) ?>"<?= $idAttr ?> class="form-select" <?= $zorunlu ?>>
                <?php foreach ($takimlar as $t): ?>
                    <option value="<?= (int)$t['takim_no'] ?>"><?= h($t['adi']) ?></option>
                <?php endforeach; ?>
            </select>
        <?php elseif ($fkBilgi && !empty($hakemHaritasi)): ?>
            <select name="<?= h($col) ?>"<?= $idAttr ?> class="form-select" <?= $zorunlu ?>>
                <?php if (!$zorunlu): ?><option value="">-- Hakem Seçilmedi --</option><?php endif; ?>
                <?php foreach ($hakemHaritasi as $hId => $hAd): ?>
                    <option value="<?= $hId ?>"><?= h($hAd) ?></option>
                <?php endforeach; ?>
            </select>
        <?php elseif (!empty($checkSecenekler)): ?>
            <select name="<?= h($col) ?>"<?= $idAttr ?> class="form-select" <?= $zorunlu ?>>
                <?php foreach ($checkSecenekler as $sec): ?>
                    <option value="<?= h($sec) ?>"><?= h($sec) ?></option>
                <?php endforeach; ?>
            </select>
        <?php elseif ($tip === 'boolean'): ?>
            <select name="<?= h($col) ?>"<?= $idAttr ?> class="form-select">
                <option value="true">Evet / Aktif</option>
                <option value="false">Hayır / İyileşti</option>
            </select>
        <?php elseif ($tip === 'date'): ?>
            <input type="date" name="<?= h($col) ?>"<?= $idAttr ?> value="<?= $idOnEki === '' && $zorunlu ? date('Y-m-d') : '' ?>" class="form-control" <?= $zorunlu ?>>
        <?php elseif (in_array($tip, ['integer', 'bigint', 'smallint'], true)): ?>
            <input type="number" name="<?= h($col) ?>"<?= $idAttr ?> min="0" value="<?= $idOnEki === '' ? '0' : '' ?>" class="form-control" <?= $zorunlu ?>>
        <?php elseif (in_array($tip, ['numeric', 'decimal', 'real', 'double precision'], true)): ?>
            <input type="number" step="0.01" min="0" name="<?= h($col) ?>"<?= $idAttr ?> value="<?= $idOnEki === '' ? '0' : '' ?>" class="form-control" <?= $zorunlu ?>>
        <?php else: ?>
            <input type="text" name="<?= h($col) ?>"<?= $idAttr ?> class="form-control" <?= $zorunlu ?>>
        <?php endif; ?>
    </div>
    <?php
}
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>İstatistik, Ceza & Sakatlık - Lig Stüdyosu</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link rel="stylesheet" href="style.css">
    <style>
        .studio-pills .nav-link {
            color: #132a1e;
            background: #ffffff;
            border: 1px solid rgba(19, 42, 30, 0.12);
            border-radius: 999px;
            padding: 0.45rem 1.05rem;
            font-size: 0.88rem;
            font-weight: 600;
            transition: all 0.18s ease;
        }
        .studio-pills .nav-link.active {
            background: #132a1e;
            color: #ffffff;
            border-color: #132a1e;
        }
        .studio-pills .nav-link .badge {
            font-size: 0.72rem;
        }
    </style>
</head>
<body>

<?php include 'navbar.php'; ?>

<div class="studio-container pb-5">

    <!-- KOMPAKT ÜST BAŞLIK ŞERİDİ -->
    <div class="editorial-header py-3 px-4 mb-3">
        <div>
            <div class="editorial-eyebrow mb-1"><i class="bi bi-activity me-1"></i> Performans, Disiplin &amp; Sağlık</div>
            <h1 class="editorial-title mb-0" style="font-size: 1.75rem;">İstatistik, Ceza &amp; Sakatlık</h1>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <?php if ($istMeta): ?>
                <button class="btn btn-primary btn-sm px-3 py-2" type="button" data-bs-toggle="collapse" data-bs-target="#yeniIstatistikPaneli">
                    <i class="bi bi-plus-lg me-1"></i> İstatistik Ekle
                </button>
            <?php endif; ?>
            <?php if ($cezaMeta): ?>
                <button class="btn btn-outline-light btn-sm rounded-pill px-3 py-2" type="button" data-bs-toggle="collapse" data-bs-target="#yeniCezaPaneli">
                    <i class="bi bi-plus-lg me-1"></i> Ceza / Kart
                </button>
            <?php endif; ?>
            <?php if ($sakatMeta): ?>
                <button class="btn btn-outline-light btn-sm rounded-pill px-3 py-2" type="button" data-bs-toggle="collapse" data-bs-target="#yeniSakatlikPaneli">
                    <i class="bi bi-plus-lg me-1"></i> Sakatlık Kaydı
                </button>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($mesaj): ?>
        <div class="alert alert-<?= h($mesajTipi) ?> alert-dismissible fade show mb-3" role="alert">
            <i class="bi <?= $mesajTipi === 'success' ? 'bi-check2-circle' : 'bi-exclamation-circle' ?> me-2"></i>
            <?= $mesaj ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <!-- EKLEME & DÜZENLEME ÇEKMECELERİ -->
    <?php if ($istMeta): ?>
        <div class="collapse <?= $aktifDrawer === 'yeniIstatistikPaneli' ? 'show' : '' ?>" id="yeniIstatistikPaneli">
            <div class="studio-drawer">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h6 class="fw-bold mb-0"><i class="bi bi-bar-chart-line-fill me-2 text-primary"></i>Yeni Maç / Oyuncu İstatistiği</h6>
                    <button type="button" class="btn-close small" data-bs-toggle="collapse" data-bs-target="#yeniIstatistikPaneli"></button>
                </div>
                <form method="POST" class="row g-3 align-items-end">
                    <input type="hidden" name="islem" value="istatistik_ekle">
                    <input type="hidden" name="aktif_tab" value="performans">
                    <?php foreach ($istMeta['sutunlar'] as $sutun):
                        $col = $sutun['column_name'];
                        if ($col === $istMeta['pk'] && !isset($istMeta['fks'][$col])) continue;
                        dinamikFormAlaniRender($sutun, $istMeta, $oyuncular, $oyuncuPkKolonu, $adKolonu, $soyadKolonu, $formaKolonu, $macHaritasi, $takimlar, $hakemHaritasi, $aktifSakatOyuncular, true);
                    endforeach; ?>
                    <div class="col-md-3 text-md-end">
                        <button type="submit" class="btn btn-primary w-100"><i class="bi bi-check2 me-1"></i> Kaydet</button>
                    </div>
                </form>
            </div>
        </div>

        <div class="collapse" id="duzenleIstatistikPaneli">
            <div class="studio-drawer" style="border-left: 4px solid #2d6a4f;">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h6 class="fw-bold mb-0"><i class="bi bi-pencil-square me-2 text-primary"></i>İstatistik Kaydını Güncelle</h6>
                    <button type="button" class="btn-close small" data-bs-toggle="collapse" data-bs-target="#duzenleIstatistikPaneli"></button>
                </div>
                <form method="POST" class="row g-3 align-items-end">
                    <input type="hidden" name="islem" value="istatistik_guncelle">
                    <input type="hidden" name="aktif_tab" value="performans">
                    <input type="hidden" name="kayit_pk" id="edit_ist_pk">
                    <?php foreach ($istMeta['sutunlar'] as $sutun):
                        $col = $sutun['column_name'];
                        if ($col === $istMeta['pk'] && !isset($istMeta['fks'][$col])) continue;
                        dinamikFormAlaniRender($sutun, $istMeta, $oyuncular, $oyuncuPkKolonu, $adKolonu, $soyadKolonu, $formaKolonu, $macHaritasi, $takimlar, $hakemHaritasi, $aktifSakatOyuncular, true, 'edit_ist_');
                    endforeach; ?>
                    <div class="col-md-3 text-md-end">
                        <button type="submit" class="btn btn-primary w-100"><i class="bi bi-check2-all me-1"></i> Güncelle</button>
                    </div>
                </form>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($cezaMeta): ?>
        <div class="collapse <?= $aktifDrawer === 'yeniCezaPaneli' ? 'show' : '' ?>" id="yeniCezaPaneli">
            <div class="studio-drawer">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h6 class="fw-bold mb-0"><i class="bi bi-card-heading me-2 text-danger"></i>Yeni Disiplin / Kart Cezası Kaydı</h6>
                    <button type="button" class="btn-close small" data-bs-toggle="collapse" data-bs-target="#yeniCezaPaneli"></button>
                </div>
                <form method="POST" class="row g-3 align-items-end">
                    <input type="hidden" name="islem" value="ceza_ekle">
                    <input type="hidden" name="aktif_tab" value="ceza">
                    <?php foreach ($cezaMeta['sutunlar'] as $sutun):
                        $col = $sutun['column_name'];
                        if ($col === $cezaMeta['pk'] && !isset($cezaMeta['fks'][$col])) continue;
                        dinamikFormAlaniRender($sutun, $cezaMeta, $oyuncular, $oyuncuPkKolonu, $adKolonu, $soyadKolonu, $formaKolonu, $macHaritasi, $takimlar, $hakemHaritasi);
                    endforeach; ?>
                    <div class="col-md-3 text-md-end">
                        <button type="submit" class="btn btn-primary w-100"><i class="bi bi-check2 me-1"></i> Kaydet</button>
                    </div>
                </form>
            </div>
        </div>

        <div class="collapse" id="duzenleCezaPaneli">
            <div class="studio-drawer" style="border-left: 4px solid #dc3545;">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h6 class="fw-bold mb-0"><i class="bi bi-pencil-square me-2 text-danger"></i>Ceza Kaydını Güncelle</h6>
                    <button type="button" class="btn-close small" data-bs-toggle="collapse" data-bs-target="#duzenleCezaPaneli"></button>
                </div>
                <form method="POST" class="row g-3 align-items-end">
                    <input type="hidden" name="islem" value="ceza_guncelle">
                    <input type="hidden" name="aktif_tab" value="ceza">
                    <input type="hidden" name="kayit_pk" id="edit_ceza_pk">
                    <?php foreach ($cezaMeta['sutunlar'] as $sutun):
                        $col = $sutun['column_name'];
                        if ($col === $cezaMeta['pk'] && !isset($cezaMeta['fks'][$col])) continue;
                        dinamikFormAlaniRender($sutun, $cezaMeta, $oyuncular, $oyuncuPkKolonu, $adKolonu, $soyadKolonu, $formaKolonu, $macHaritasi, $takimlar, $hakemHaritasi, [], false, 'edit_ceza_');
                    endforeach; ?>
                    <div class="col-md-3 text-md-end">
                        <button type="submit" class="btn btn-primary w-100"><i class="bi bi-check2-all me-1"></i> Güncelle</button>
                    </div>
                </form>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($sakatMeta): ?>
        <div class="collapse <?= $aktifDrawer === 'yeniSakatlikPaneli' ? 'show' : '' ?>" id="yeniSakatlikPaneli">
            <div class="studio-drawer">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h6 class="fw-bold mb-0"><i class="bi bi-bandaid-fill me-2 text-warning"></i>Yeni Sakatlık &amp; Sağlık Kaydı</h6>
                    <button type="button" class="btn-close small" data-bs-toggle="collapse" data-bs-target="#yeniSakatlikPaneli"></button>
                </div>
                <form method="POST" class="row g-3 align-items-end">
                    <input type="hidden" name="islem" value="sakatlik_ekle">
                    <input type="hidden" name="aktif_tab" value="sakatlik">
                    <?php foreach ($sakatMeta['sutunlar'] as $sutun):
                        $col = $sutun['column_name'];
                        if ($col === $sakatMeta['pk'] && !isset($sakatMeta['fks'][$col])) continue;
                        dinamikFormAlaniRender($sutun, $sakatMeta, $oyuncular, $oyuncuPkKolonu, $adKolonu, $soyadKolonu, $formaKolonu, $macHaritasi, $takimlar, $hakemHaritasi);
                    endforeach; ?>
                    <div class="col-md-3 text-md-end">
                        <button type="submit" class="btn btn-primary w-100"><i class="bi bi-check2 me-1"></i> Kaydet</button>
                    </div>
                </form>
            </div>
        </div>

        <div class="collapse" id="duzenleSakatlikPaneli">
            <div class="studio-drawer" style="border-left: 4px solid #d97706;">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h6 class="fw-bold mb-0"><i class="bi bi-pencil-square me-2 text-warning"></i>Sakatlık Durumunu Güncelle</h6>
                    <button type="button" class="btn-close small" data-bs-toggle="collapse" data-bs-target="#duzenleSakatlikPaneli"></button>
                </div>
                <form method="POST" class="row g-3 align-items-end">
                    <input type="hidden" name="islem" value="sakatlik_guncelle">
                    <input type="hidden" name="aktif_tab" value="sakatlik">
                    <input type="hidden" name="kayit_pk" id="edit_sakat_pk">
                    <?php foreach ($sakatMeta['sutunlar'] as $sutun):
                        $col = $sutun['column_name'];
                        if ($col === $sakatMeta['pk'] && !isset($sakatMeta['fks'][$col])) continue;
                        dinamikFormAlaniRender($sutun, $sakatMeta, $oyuncular, $oyuncuPkKolonu, $adKolonu, $soyadKolonu, $formaKolonu, $macHaritasi, $takimlar, $hakemHaritasi, [], false, 'edit_sakat_');
                    endforeach; ?>
                    <div class="col-md-3 text-md-end">
                        <button type="submit" class="btn btn-primary w-100"><i class="bi bi-check2-all me-1"></i> Güncelle</button>
                    </div>
                </form>
            </div>
        </div>
    <?php endif; ?>

    <!-- SEKMELER (TABS) + KULÜP FİLTRESİ -->
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4">
        <ul class="nav nav-pills studio-pills gap-2" id="istCezaTabs" role="tablist">
            <li class="nav-item" role="presentation">
                <button class="nav-link <?= $aktifTab === 'performans' ? 'active' : '' ?>"
                        id="tab-performans-btn"
                        data-bs-toggle="pill"
                        data-bs-target="#tab-performans"
                        type="button"
                        role="tab">
                    <i class="bi bi-bar-chart-line me-1"></i> Performans &amp; Gol Krallığı
                    <span class="badge bg-success ms-1"><?= count($istatistikKayitlari) ?></span>
                </button>
            </li>
            <li class="nav-item" role="presentation">
                <button class="nav-link <?= $aktifTab === 'ceza' ? 'active' : '' ?>"
                        id="tab-ceza-btn"
                        data-bs-toggle="pill"
                        data-bs-target="#tab-ceza"
                        type="button"
                        role="tab">
                    <i class="bi bi-shield-exclamation me-1"></i> Disiplin &amp; Cezalar
                    <span class="badge bg-danger ms-1"><?= count($cezaKayitlari) ?></span>
                </button>
            </li>
            <li class="nav-item" role="presentation">
                <button class="nav-link <?= $aktifTab === 'sakatlik' ? 'active' : '' ?>"
                        id="tab-sakatlik-btn"
                        data-bs-toggle="pill"
                        data-bs-target="#tab-sakatlik"
                        type="button"
                        role="tab">
                    <i class="bi bi-heart-pulse me-1"></i> Sakatlık Raporları
                    <span class="badge bg-warning text-dark ms-1"><?= count($aktifSakatOyuncular) ?> Aktif / <?= count($sakatlikKayitlari) ?></span>
                </button>
            </li>
        </ul>

        <form method="GET" class="d-flex align-items-center gap-2">
            <select name="takim_no" class="form-select form-select-sm rounded-pill px-3" style="width: auto;" onchange="this.form.submit()">
                <option value="">Tüm Kulüpler</option>
                <?php foreach ($takimlar as $t): ?>
                    <option value="<?= (int)$t['takim_no'] ?>" <?= $seciliTakim === (int)$t['takim_no'] ? 'selected' : '' ?>>
                        <?= h($t['adi']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <?php if ($seciliTakim !== null): ?>
                <a href="istatistik_ceza.php" class="btn btn-outline-secondary btn-sm rounded-pill">Sıfırla</a>
            <?php endif; ?>
        </form>
    </div>

    <div class="tab-content" id="istCezaTabContent">

        <!-- SEKME 1: PERFORMANS & GOL KRALLIĞI -->
        <div class="tab-pane fade <?= $aktifTab === 'performans' ? 'show active' : '' ?>" id="tab-performans" role="tabpanel">
            <?php if (!empty($golKralligi) && $golKolonu !== null): ?>
                <div class="row g-3 mb-4 align-items-stretch">
                    <div class="col-lg-6">
                        <div class="card p-3 h-100">
                            <div class="d-flex justify-content-between align-items-center mb-2">
                                <span class="fw-bold small text-uppercase text-muted">Gol &amp; Asist Liderleri</span>
                                <span class="badge bg-primary">Toplam <?= $toplamGol ?> Gol</span>
                            </div>
                            <div class="d-flex flex-column gap-2">
                                <?php foreach (array_slice($golKralligi, 0, 4) as $sira => $lider):
                                    $bilgi = $oyuncuHaritasi[$lider['oyuncu_no']] ?? ['tam_ad' => 'Oyuncu #' . $lider['oyuncu_no'], 'takim_adi' => '-'];
                                ?>
                                    <div class="d-flex align-items-center justify-content-between py-1 px-2 rounded-3" style="background: #f6f8f7;">
                                        <div class="d-flex align-items-center gap-2">
                                            <span class="badge bg-dark rounded-pill"><?= $sira + 1 ?></span>
                                            <div>
                                                <div class="fw-bold small"><?= h($bilgi['tam_ad']) ?></div>
                                                <div class="text-muted" style="font-size: 0.7rem;"><?= h($bilgi['takim_adi']) ?></div>
                                            </div>
                                        </div>
                                        <div>
                                            <span class="score-pill" style="padding: 0.15rem 0.5rem; font-size: 0.78rem;"><?= (int)$lider['gol'] ?> G</span>
                                            <?php if ($asistKolonu): ?>
                                                <span class="text-muted small ms-1"><?= (int)$lider['asist'] ?> A</span>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </div>

                    <div class="col-lg-6">
                        <div class="card p-3 h-100" style="min-height: 220px;">
                            <div class="d-flex justify-content-between align-items-center mb-2">
                                <span class="fw-bold small text-uppercase text-muted">Performans Dağılımı</span>
                                <span class="text-muted small">İlk 6 Oyuncu</span>
                            </div>
                            <div style="height: 185px;">
                                <canvas id="golKartGrafigi" data-chart-payload="<?= h(json_encode($chartPayload, JSON_UNESCAPED_UNICODE)) ?>"></canvas>
                            </div>
                        </div>
                    </div>
                </div>
            <?php endif; ?>

            <?php if ($istMeta): ?>
                <div class="card">
                    <div class="card-header bg-white py-3 d-flex flex-wrap justify-content-between align-items-center gap-2 border-0">
                        <span class="fw-bold">Maç &amp; Oyuncu İstatistik Kayıtları</span>
                        <div class="input-group input-group-sm" style="max-width: 260px;">
                            <span class="input-group-text bg-light border-0"><i class="bi bi-search text-muted"></i></span>
                            <input type="text" class="form-control bg-light border-0" placeholder="Futbolcu veya maç ara..." data-live-search data-target="#istTabloGovde">
                        </div>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead class="table-dark">
                                <tr>
                                    <?php foreach ($istMeta['sutun_adlari'] as $col):
                                        if ($col === $istMeta['pk'] && !isset($istMeta['fks'][$col])) continue;
                                    ?>
                                        <th class="text-nowrap"><?= h(sutunEtiketi($col)) ?></th>
                                    <?php endforeach; ?>
                                    <th class="text-end text-nowrap">İşlem</th>
                                </tr>
                            </thead>
                            <tbody id="istTabloGovde">
                                <?php if (empty($istatistikKayitlari)): ?>
                                    <tr><td colspan="<?= count($istMeta['sutun_adlari']) ?>" class="text-center text-muted py-4 small">Henüz istatistik kaydı bulunmuyor.</td></tr>
                                <?php else: ?>
                                    <?php foreach ($istatistikKayitlari as $satir):
                                        $pkJson = satirPkJson($satir, $istMeta['pk_kolonlari']);
                                    ?>
                                        <tr data-search-item>
                                            <?php foreach ($istMeta['sutun_adlari'] as $col):
                                                if ($col === $istMeta['pk'] && !isset($istMeta['fks'][$col])) continue;
                                                $val = $satir[$col] ?? null;
                                            ?>
                                                <td>
                                                    <?php if ($col === 'oyuncu_no' && isset($oyuncuHaritasi[(int)$val])): ?>
                                                        <div class="fw-bold"><?= h($oyuncuHaritasi[(int)$val]['tam_ad']) ?></div>
                                                        <div class="text-muted" style="font-size: 0.72rem;"><?= h($oyuncuHaritasi[(int)$val]['takim_adi']) ?></div>
                                                    <?php elseif ($col === 'mac_no' && isset($macHaritasi[(int)$val])): ?>
                                                        <span class="small fw-semibold"><?= h($macHaritasi[(int)$val]) ?></span>
                                                    <?php elseif ($col === $golKolonu || $col === $asistKolonu): ?>
                                                        <span class="score-pill" style="padding: 0.18rem 0.55rem; font-size: 0.8rem;"><?= (int)$val ?></span>
                                                    <?php else: ?>
                                                        <?= h($val ?? '-') ?>
                                                    <?php endif; ?>
                                                </td>
                                            <?php endforeach; ?>
                                            <td class="text-end text-nowrap">
                                                <button type="button"
                                                        class="btn btn-soft btn-sm me-1"
                                                        onclick='StudioEditor.ac("duzenleIstatistikPaneli", <?= json_encode($satir, JSON_UNESCAPED_UNICODE) ?>, "edit_ist_", "edit_ist_pk", <?= json_encode($pkJson) ?>)'>
                                                    <i class="bi bi-pencil-square"></i>
                                                </button>
                                                <form method="POST" class="d-inline" onsubmit="return confirm('Bu istatistik kaydını silmek istediğine emin misin?');">
                                                    <input type="hidden" name="islem" value="istatistik_sil">
                                                    <input type="hidden" name="aktif_tab" value="performans">
                                                    <input type="hidden" name="kayit_pk" value="<?= h($pkJson) ?>">
                                                    <button type="submit" class="btn btn-outline-danger btn-sm"><i class="bi bi-trash3"></i></button>
                                                </form>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            <?php endif; ?>
        </div>

        <!-- SEKME 2: DİSİPLİN & CEZALAR -->
        <div class="tab-pane fade <?= $aktifTab === 'ceza' ? 'show active' : '' ?>" id="tab-ceza" role="tabpanel">
            <?php if ($cezaMeta): ?>
                <div class="card">
                    <div class="card-header bg-white py-3 d-flex flex-wrap justify-content-between align-items-center gap-2 border-0">
                        <span class="fw-bold">Disiplin &amp; Kart Cezası Kayıtları</span>
                        <div class="input-group input-group-sm" style="max-width: 260px;">
                            <span class="input-group-text bg-light border-0"><i class="bi bi-search text-muted"></i></span>
                            <input type="text" class="form-control bg-light border-0" placeholder="Futbolcu veya ceza ara..." data-live-search data-target="#cezaTabloGovde">
                        </div>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead class="table-dark">
                                <tr>
                                    <?php foreach ($cezaMeta['sutun_adlari'] as $col):
                                        if ($col === $cezaMeta['pk'] && !isset($cezaMeta['fks'][$col])) continue;
                                    ?>
                                        <th class="text-nowrap"><?= h(sutunEtiketi($col)) ?></th>
                                    <?php endforeach; ?>
                                    <th class="text-end text-nowrap">İşlem</th>
                                </tr>
                            </thead>
                            <tbody id="cezaTabloGovde">
                                <?php if (empty($cezaKayitlari)): ?>
                                    <tr><td colspan="<?= count($cezaMeta['sutun_adlari']) ?>" class="text-center text-muted py-4 small">Kayıtlı kart veya disiplin cezası bulunmuyor.</td></tr>
                                <?php else: ?>
                                    <?php foreach ($cezaKayitlari as $satir):
                                        $pkJson = satirPkJson($satir, $cezaMeta['pk_kolonlari']);
                                    ?>
                                        <tr data-search-item>
                                            <?php foreach ($cezaMeta['sutun_adlari'] as $col):
                                                if ($col === $cezaMeta['pk'] && !isset($cezaMeta['fks'][$col])) continue;
                                                $val = $satir[$col] ?? null;
                                                $strVal = (string)($val ?? '-');
                                            ?>
                                                <td>
                                                    <?php if ($col === 'oyuncu_no' && isset($oyuncuHaritasi[(int)$val])): ?>
                                                        <div class="fw-bold"><?= h($oyuncuHaritasi[(int)$val]['tam_ad']) ?></div>
                                                        <div class="text-muted" style="font-size: 0.72rem;"><?= h($oyuncuHaritasi[(int)$val]['takim_adi']) ?></div>
                                                    <?php elseif ($col === 'mac_no' && isset($macHaritasi[(int)$val])): ?>
                                                        <span class="small fw-semibold"><?= h($macHaritasi[(int)$val]) ?></span>
                                                    <?php elseif (mb_stripos($strVal, 'kırmızı', 0, 'UTF-8') !== false || mb_stripos($strVal, 'kirmizi', 0, 'UTF-8') !== false): ?>
                                                        <span class="badge bg-danger"><i class="bi bi-square-fill me-1"></i><?= h($strVal) ?></span>
                                                    <?php elseif (mb_stripos($strVal, 'sarı', 0, 'UTF-8') !== false || mb_stripos($strVal, 'sari', 0, 'UTF-8') !== false): ?>
                                                        <span class="badge bg-warning text-dark"><i class="bi bi-square-fill me-1"></i><?= h($strVal) ?></span>
                                                    <?php else: ?>
                                                        <?= h($strVal) ?>
                                                    <?php endif; ?>
                                                </td>
                                            <?php endforeach; ?>
                                            <td class="text-end text-nowrap">
                                                <button type="button"
                                                        class="btn btn-soft btn-sm me-1"
                                                        onclick='StudioEditor.ac("duzenleCezaPaneli", <?= json_encode($satir, JSON_UNESCAPED_UNICODE) ?>, "edit_ceza_", "edit_ceza_pk", <?= json_encode($pkJson) ?>)'>
                                                    <i class="bi bi-pencil-square"></i>
                                                </button>
                                                <form method="POST" class="d-inline" onsubmit="return confirm('Bu ceza kaydını silmek istediğine emin misin?');">
                                                    <input type="hidden" name="islem" value="ceza_sil">
                                                    <input type="hidden" name="aktif_tab" value="ceza">
                                                    <input type="hidden" name="kayit_pk" value="<?= h($pkJson) ?>">
                                                    <button type="submit" class="btn btn-outline-danger btn-sm"><i class="bi bi-trash3"></i></button>
                                                </form>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            <?php endif; ?>
        </div>

        <!-- SEKME 3: SAKATLIK RAPORLARI -->
        <div class="tab-pane fade <?= $aktifTab === 'sakatlik' ? 'show active' : '' ?>" id="tab-sakatlik" role="tabpanel">
            <?php if ($sakatMeta): ?>
                <div class="card">
                    <div class="card-header bg-white py-3 d-flex flex-wrap justify-content-between align-items-center gap-2 border-0">
                        <span class="fw-bold">Sakatlık &amp; Sağlık Raporları</span>
                        <div class="input-group input-group-sm" style="max-width: 260px;">
                            <span class="input-group-text bg-light border-0"><i class="bi bi-search text-muted"></i></span>
                            <input type="text" class="form-control bg-light border-0" placeholder="Futbolcu veya sakatlık ara..." data-live-search data-target="#sakatTabloGovde">
                        </div>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead class="table-dark">
                                <tr>
                                    <?php foreach ($sakatMeta['sutun_adlari'] as $col):
                                        if ($col === $sakatMeta['pk'] && !isset($sakatMeta['fks'][$col])) continue;
                                    ?>
                                        <th class="text-nowrap"><?= h(sutunEtiketi($col)) ?></th>
                                    <?php endforeach; ?>
                                    <th class="text-nowrap">Durum</th>
                                    <th class="text-end text-nowrap">İşlem</th>
                                </tr>
                            </thead>
                            <tbody id="sakatTabloGovde">
                                <?php if (empty($sakatlikKayitlari)): ?>
                                    <tr><td colspan="<?= count($sakatMeta['sutun_adlari']) + 1 ?>" class="text-center text-muted py-4 small">Kayıtlı sakatlık raporu bulunmuyor.</td></tr>
                                <?php else: ?>
                                    <?php foreach ($sakatlikKayitlari as $satir):
                                        $pkJson = satirPkJson($satir, $sakatMeta['pk_kolonlari']);
                                        $bitis = $satir['bitis_tarihi'] ?? null;
                                        $tedaviSuruyor = ($bitis === null || $bitis === '' || $bitis >= $bugun);
                                    ?>
                                        <tr data-search-item>
                                            <?php foreach ($sakatMeta['sutun_adlari'] as $col):
                                                if ($col === $sakatMeta['pk'] && !isset($sakatMeta['fks'][$col])) continue;
                                                $val = $satir[$col] ?? null;
                                            ?>
                                                <td>
                                                    <?php if ($col === 'oyuncu_no' && isset($oyuncuHaritasi[(int)$val])): ?>
                                                        <div class="fw-bold"><?= h($oyuncuHaritasi[(int)$val]['tam_ad']) ?></div>
                                                        <div class="text-muted" style="font-size: 0.72rem;"><?= h($oyuncuHaritasi[(int)$val]['takim_adi']) ?></div>
                                                    <?php else: ?>
                                                        <?= h($val ?? '-') ?>
                                                    <?php endif; ?>
                                                </td>
                                            <?php endforeach; ?>
                                            <td>
                                                <span class="badge <?= $tedaviSuruyor ? 'bg-danger' : 'bg-success' ?>">
                                                    <?= $tedaviSuruyor ? 'Tedavisi Sürüyor' : 'İyileşti' ?>
                                                </span>
                                            </td>
                                            <td class="text-end text-nowrap">
                                                <button type="button"
                                                        class="btn btn-soft btn-sm me-1"
                                                        onclick='StudioEditor.ac("duzenleSakatlikPaneli", <?= json_encode($satir, JSON_UNESCAPED_UNICODE) ?>, "edit_sakat_", "edit_sakat_pk", <?= json_encode($pkJson) ?>)'>
                                                    <i class="bi bi-pencil-square me-1"></i>Güncelle
                                                </button>
                                                <form method="POST" class="d-inline" onsubmit="return confirm('Bu sakatlık kaydını silmek istediğine emin misin?');">
                                                    <input type="hidden" name="islem" value="sakatlik_sil">
                                                    <input type="hidden" name="aktif_tab" value="sakatlik">
                                                    <input type="hidden" name="kayit_pk" value="<?= h($pkJson) ?>">
                                                    <button type="submit" class="btn btn-outline-danger btn-sm"><i class="bi bi-trash3"></i></button>
                                                </form>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            <?php endif; ?>
        </div>

    </div>
</div>

<footer class="designer-footer">
    Sima Nur Güler • Veritabanı Yönetim Sistemleri Projesi
</footer>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.3/dist/chart.umd.min.js"></script>
<script src="app.js"></script>
</body>
</html>