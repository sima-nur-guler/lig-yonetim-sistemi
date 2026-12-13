<?php
require_once 'db.php';

$mesaj = null;
$mesajTipi = 'success';
$aktifDrawer = null;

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
    return isset($sutunlar[0]['column_name']) ? [$sutunlar[0]['column_name']] : ['transfer_no'];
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

function sutunEtiketi(string $col): string {
    $harita = [
        'oyuncu_no' => 'Futbolcu',
        'eski_takim_no' => 'Eski Kulüp (Gönderen)',
        'gonderen_takim_no' => 'Gönderen Kulüp',
        'kaynak_takim_no' => 'Eski Kulüp',
        'onceki_takim_no' => 'Önceki Kulüp',
        'cikis_takim_no' => 'Çıkış Kulübü',
        'yeni_takim_no' => 'Yeni Kulüp (Alan)',
        'alan_takim_no' => 'Alan Kulüp',
        'hedef_takim_no' => 'Yeni Kulüp',
        'giris_takim_no' => 'Yeni Kulüp',
        'takim_no' => 'Transfer Olduğu Kulüp',
        'transfer_tarihi' => 'Transfer Tarihi',
        'tarih' => 'Transfer Tarihi',
        'bonservis_bedeli' => 'Bonservis Bedeli (€)',
        'bonservis' => 'Bonservis Bedeli (€)',
        'transfer_bedeli' => 'Transfer Bedeli (€)',
        'bedel' => 'Transfer Bedeli (€)',
        'ucret' => 'Transfer Ücreti (€)',
        'tur' => 'Transfer Türü',
        'transfer_turu' => 'Transfer Türü',
        'transfer_tipi' => 'Transfer Tipi',
        'sozlesme_suresi' => 'Sözleşme Süresi (Yıl)',
        'sozlesme_bitis' => 'Sözleşme Bitiş Tarihi',
        'sozlesme_bitis_tarihi' => 'Sözleşme Bitiş Tarihi',
        'kiralik_mi' => 'Kiralık Transfer mi?',
        'aciklama' => 'Açıklama / Not'
    ];
    return $harita[$col] ?? mb_convert_case(str_replace('_', ' ', $col), MB_CASE_TITLE, 'UTF-8');
}

$tumTablolar   = mevcutTablolariGetir($pdo);
$transferTablo = tabloBul($tumTablolar, ['Transfer', 'Sozlesme']);

$oyuncuSutunlar    = tabloSutunlariGetir($pdo, 'Oyuncular');
$oyuncuSutunAdlari = array_column($oyuncuSutunlar, 'column_name');
$oyuncuPkKolonu    = tabloPkKolonlariGetir($pdo, 'Oyuncular', $oyuncuSutunlar)[0] ?? 'oyuncu_no';
$adKolonu          = in_array('adi', $oyuncuSutunAdlari, true) ? 'adi' : 'ad';
$soyadKolonu       = in_array('soyadi', $oyuncuSutunAdlari, true) ? 'soyadi' : 'soyad';
$formaKolonu       = in_array('forma_no', $oyuncuSutunAdlari, true) ? 'forma_no' : (in_array('forma_numarasi', $oyuncuSutunAdlari, true) ? 'forma_numarasi' : null);
$mevkiKolonu       = in_array('mevki', $oyuncuSutunAdlari, true) ? 'mevki' : (in_array('pozisyon', $oyuncuSutunAdlari, true) ? 'pozisyon' : null);

$transferMeta = null;
if ($transferTablo) {
    $tSutunlar = tabloSutunlariGetir($pdo, $transferTablo);
    $tPkKolonlari = tabloPkKolonlariGetir($pdo, $transferTablo, $tSutunlar);
    $transferMeta = [
        'tablo' => $transferTablo,
        'sutunlar' => $tSutunlar,
        'sutun_adlari' => array_column($tSutunlar, 'column_name'),
        'pk' => $tPkKolonlari[0] ?? 'transfer_no',
        'pk_kolonlari' => $tPkKolonlari,
        'fks' => tabloFkHaritasiGetir($pdo, $transferTablo),
        'checks' => tabloCheckSecenekleriGetir($pdo, $transferTablo)
    ];
}

$eskiTakimKolonu = null;
$yeniTakimKolonu = null;
$takimSutunAdaylari = [];

if ($transferMeta) {
    foreach ($transferMeta['sutun_adlari'] as $col) {
        $fkTablo = $transferMeta['fks'][$col]['tablo'] ?? null;
        if ($fkTablo === 'Takimlar' || preg_match('/takim/i', $col)) {
            $takimSutunAdaylari[] = $col;
            if (preg_match('/(eski|gonderen|kaynak|onceki|cikis)/i', $col)) {
                $eskiTakimKolonu = $col;
            } elseif (preg_match('/(yeni|alan|hedef|giris)/i', $col)) {
                $yeniTakimKolonu = $col;
            }
        }
    }
    if ($yeniTakimKolonu === null) {
        if (count($takimSutunAdaylari) >= 2) {
            $eskiTakimKolonu = $eskiTakimKolonu ?? $takimSutunAdaylari[0];
            $yeniTakimKolonu = ($takimSutunAdaylari[0] === $eskiTakimKolonu) ? $takimSutunAdaylari[1] : $takimSutunAdaylari[0];
        } elseif (count($takimSutunAdaylari) === 1) {
            $yeniTakimKolonu = $takimSutunAdaylari[0];
        }
    }
}

$takimlar = $pdo->query('SELECT takim_no, adi, aktif_mi FROM "Takimlar" ORDER BY aktif_mi DESC, adi ASC')->fetchAll(PDO::FETCH_ASSOC);
$takimHaritasi = [];
foreach ($takimlar as $t) {
    $takimHaritasi[(int)$t['takim_no']] = $t['adi'];
}

$oyuncuOrder = 't.adi ASC, o."' . $adKolonu . '" ASC';
$oyuncular = $pdo->query('
    SELECT o.*, t.adi AS takim_adi
    FROM "Oyuncular" o
    LEFT JOIN "Takimlar" t ON o.takim_no = t.takim_no
    ORDER BY ' . $oyuncuOrder
)->fetchAll(PDO::FETCH_ASSOC);

$oyuncuHaritasi = [];
foreach ($oyuncular as $o) {
    $id = (int)$o[$oyuncuPkKolonu];
    $tamAd = trim(($o[$adKolonu] ?? '') . ' ' . ($o[$soyadKolonu] ?? ''));
    if ($tamAd === '') $tamAd = 'Oyuncu #' . $id;
    $oyuncuHaritasi[$id] = [
        'tam_ad' => $tamAd,
        'forma' => $formaKolonu ? ($o[$formaKolonu] ?? $id) : $id,
        'mevki' => $mevkiKolonu ? ($o[$mevkiKolonu] ?? '-') : '-',
        'takim_no' => isset($o['takim_no']) && $o['takim_no'] !== null ? (int)$o['takim_no'] : null,
        'takim_adi' => $o['takim_adi'] ?? 'Kulüpsüz'
    ];
}

// POST İŞLEMLERİ
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $transferMeta !== null) {
    $islem = $_POST['islem'] ?? '';

    try {
        if ($islem === 'transfer_ekle') {
            $aktifDrawer = 'yeniTransferPaneli';
            $tablo = $transferMeta['tablo'];
            $pk = $transferMeta['pk'];

            $secilenOyuncuId = isset($_POST['oyuncu_no']) && $_POST['oyuncu_no'] !== '' ? (int)$_POST['oyuncu_no'] : null;
            $mevcutOyuncuKulupId = ($secilenOyuncuId !== null && isset($oyuncuHaritasi[$secilenOyuncuId]))
                ? $oyuncuHaritasi[$secilenOyuncuId]['takim_no']
                : null;

            $formEskiTakimId = ($eskiTakimKolonu && isset($_POST[$eskiTakimKolonu]) && $_POST[$eskiTakimKolonu] !== '')
                ? (int)$_POST[$eskiTakimKolonu]
                : $mevcutOyuncuKulupId;

            $hedefTakimId = ($yeniTakimKolonu && isset($_POST[$yeniTakimKolonu]) && $_POST[$yeniTakimKolonu] !== '')
                ? (int)$_POST[$yeniTakimKolonu]
                : null;

            if ($hedefTakimId !== null) {
                $hedefKulupAdi = $takimHaritasi[$hedefTakimId] ?? ('Kulüp #' . $hedefTakimId);
                if ($formEskiTakimId !== null && $formEskiTakimId === $hedefTakimId) {
                    throw new RuntimeException("Geçersiz Transfer: Gönderen kulüp ile yeni kulüp aynı olamaz ({$hedefKulupAdi}).");
                }
                if ($mevcutOyuncuKulupId !== null && $mevcutOyuncuKulupId === $hedefTakimId) {
                    throw new RuntimeException("Geçersiz Transfer: Seçilen futbolcu halihazırda {$hedefKulupAdi} oyuncusudur.");
                }
            }

            $pdo->beginTransaction();

            $kolonlar = [];
            $paramlar = [];
            $degerler = [];

            foreach ($transferMeta['sutunlar'] as $sutun) {
                $col = $sutun['column_name'];
                $tip = $sutun['data_type'];
                $bosOlabilir = ($sutun['is_nullable'] === 'YES');

                if ($col === $pk && !isset($transferMeta['fks'][$col])) {
                    if (!otomatikDegerUretiyorMu($sutun)) {
                        $yeniId = (int)$pdo->query('SELECT COALESCE(MAX("' . $pk . '"), 0) + 1 FROM "' . $tablo . '"')->fetchColumn();
                        $kolonlar[] = '"' . $col . '"';
                        $paramlar[] = ':' . $col;
                        $degerler[':' . $col] = [$yeniId, PDO::PARAM_INT];
                    }
                    continue;
                }

                $hamDeger = $_POST[$col] ?? null;
                if ($col === $eskiTakimKolonu && ($hamDeger === '' || $hamDeger === null) && $mevcutOyuncuKulupId !== null) {
                    $hamDeger = $mevcutOyuncuKulupId;
                }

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

            if ($secilenOyuncuId !== null && $hedefTakimId !== null) {
                $upd = $pdo->prepare('UPDATE "Oyuncular" SET takim_no = :yeni_takim WHERE "' . $oyuncuPkKolonu . '" = :oyuncu_no');
                $upd->execute([':yeni_takim' => $hedefTakimId, ':oyuncu_no' => $secilenOyuncuId]);
            }

            $pdo->commit();
            $aktifDrawer = null;
            $mesaj = "Transfer kaydı tamamlandı ve futbolcunun kulüp lisansı yeni takımına güncellendi.";
        } elseif ($islem === 'transfer_sil') {
            $pkVeri = json_decode((string)($_POST['kayit_pk'] ?? '{}'), true);
            if (is_array($pkVeri) && !empty($pkVeri)) {
                $whereParcalari = [];
                $params = [];
                foreach ($transferMeta['pk_kolonlari'] as $idx => $pkKol) {
                    if (array_key_exists($pkKol, $pkVeri)) {
                        $paramAdi = ':pk_' . $idx;
                        $whereParcalari[] = '"' . $pkKol . '" = ' . $paramAdi;
                        $params[$paramAdi] = $pkVeri[$pkKol];
                    }
                }
                if (!empty($whereParcalari)) {
                    $pdo->prepare('DELETE FROM "' . $transferMeta['tablo'] . '" WHERE ' . implode(' AND ', $whereParcalari))
                        ->execute($params);
                    $mesaj = "Transfer kaydı listeden silindi.";
                }
            }
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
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

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $mesajTipi === 'success') {
    $oyuncular = $pdo->query('
        SELECT o.*, t.adi AS takim_adi
        FROM "Oyuncular" o
        LEFT JOIN "Takimlar" t ON o.takim_no = t.takim_no
        ORDER BY ' . $oyuncuOrder
    )->fetchAll(PDO::FETCH_ASSOC);

    $oyuncuHaritasi = [];
    foreach ($oyuncular as $o) {
        $id = (int)$o[$oyuncuPkKolonu];
        $tamAd = trim(($o[$adKolonu] ?? '') . ' ' . ($o[$soyadKolonu] ?? ''));
        $oyuncuHaritasi[$id] = [
            'tam_ad' => $tamAd,
            'forma' => $formaKolonu ? ($o[$formaKolonu] ?? $id) : $id,
            'mevki' => $mevkiKolonu ? ($o[$mevkiKolonu] ?? '-') : '-',
            'takim_no' => isset($o['takim_no']) && $o['takim_no'] !== null ? (int)$o['takim_no'] : null,
            'takim_adi' => $o['takim_adi'] ?? 'Kulüpsüz'
        ];
    }
}

$transferKayitlari = [];
$tarihKolonu = null;
$bedelKolonu = null;
$turKolonu   = null;

if ($transferMeta) {
    foreach ($transferMeta['sutun_adlari'] as $col) {
        if ($tarihKolonu === null && mb_stripos($col, 'tarih', 0, 'UTF-8') !== false) $tarihKolonu = $col;
        if ($bedelKolonu === null && preg_match('/(bedel|bonservis|ucret|fiyat|tutar)/i', $col)) $bedelKolonu = $col;
        if ($turKolonu === null && preg_match('/(tur|tip|statu|durum)/i', $col)) $turKolonu = $col;
    }
    $orderCol = $tarihKolonu ? '"' . $tarihKolonu . '" DESC, "' . $transferMeta['pk'] . '" DESC' : '"' . $transferMeta['pk'] . '" DESC';
    $transferKayitlari = $pdo->query('SELECT * FROM "' . $transferMeta['tablo'] . '" ORDER BY ' . $orderCol)->fetchAll(PDO::FETCH_ASSOC);
}

$toplamBonservis = 0.0;
$rekorTransfer   = null;
$rekorBedel      = -1.0;

foreach ($transferKayitlari as $tr) {
    if ($bedelKolonu !== null && isset($tr[$bedelKolonu])) {
        $b = (float)$tr[$bedelKolonu];
        $toplamBonservis += $b;
        if ($b > $rekorBedel) {
            $rekorBedel = $b;
            $rekorTransfer = $tr;
        }
    }
}

function paraFormatla(float $tutar): string {
    return $tutar <= 0 ? 'Bedelsiz' : number_format($tutar, 0, ',', '.') . ' €';
}

function takimKisaltma(string $ad): string {
    $temiz = mb_strtoupper(trim($ad), 'UTF-8');
    if (str_starts_with($temiz, 'BEŞ')) return 'BJK';
    if (str_starts_with($temiz, 'FEN')) return 'FB';
    if (str_starts_with($temiz, 'GAL')) return 'GS';
    if (str_starts_with($temiz, 'TRA')) return 'TS';
    if ($temiz === 'SERBEST' || $temiz === 'KULÜPSÜZ' || $temiz === '-') return 'SRB';
    return mb_substr($temiz, 0, 3, 'UTF-8');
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
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Transfer Merkezi - Lig Stüdyosu</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link rel="stylesheet" href="style.css">
</head>
<body>

<?php include 'navbar.php'; ?>

<div class="studio-container pb-5">

    <div class="editorial-header">
        <div>
            <div class="editorial-eyebrow"><i class="bi bi-arrow-left-right me-1"></i> Bonservis &amp; Kadro Hareketleri</div>
            <h1 class="editorial-title">Transfer Merkezi</h1>
            <p class="editorial-subtitle">Kulüpler arası futbolcu transferlerini kaydet, bonservis hacmini ve kadro değişimlerini takip et.</p>
        </div>
        <?php if ($transferMeta): ?>
            <button class="btn btn-primary" type="button" data-bs-toggle="collapse" data-bs-target="#yeniTransferPaneli">
                <i class="bi bi-plus-circle-fill me-1"></i> Yeni Transfer Kaydı
            </button>
        <?php endif; ?>
    </div>

    <?php if ($mesaj): ?>
        <div class="alert alert-<?= h($mesajTipi) ?> alert-dismissible fade show mb-4" role="alert">
            <i class="bi <?= $mesajTipi === 'success' ? 'bi-check2-circle' : 'bi-exclamation-circle' ?> me-2"></i>
            <?= $mesaj ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <!-- AÇILIR ÇEKMECE: YENİ TRANSFER KAYDI + JS CANLI ÖNİZLEME -->
    <?php if ($transferMeta): ?>
        <div class="collapse <?= $aktifDrawer === 'yeniTransferPaneli' ? 'show' : '' ?>" id="yeniTransferPaneli">
            <div class="studio-drawer">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h6 class="fw-bold mb-0"><i class="bi bi-arrow-left-right me-2 text-primary"></i>Yeni Futbolcu Transfer İşlemi</h6>
                    <button type="button" class="btn-close small" data-bs-toggle="collapse" data-bs-target="#yeniTransferPaneli"></button>
                </div>

                <!-- JS Canlı Transfer Önizleme Şeridi -->
                <div id="transferCanliOnizleme" class="d-flex flex-wrap align-items-center justify-content-between gap-2 bg-light rounded-3 px-3 py-2 mb-3 border">
                    <div class="small">
                        <span class="text-muted me-1">Canlı Önizleme:</span>
                        <strong data-preview-oyuncu>-</strong>
                    </div>
                    <div class="d-flex align-items-center gap-2 small">
                        <span class="badge bg-secondary" data-preview-eski>-</span>
                        <i class="bi bi-arrow-right text-primary fw-bold"></i>
                        <span class="badge bg-primary" data-preview-yeni>-</span>
                        <span class="score-pill ms-2" style="padding: 0.15rem 0.55rem; font-size: 0.78rem;" data-preview-bedel>Bedelsiz</span>
                    </div>
                </div>

                <form method="POST" class="row g-3 align-items-end">
                    <input type="hidden" name="islem" value="transfer_ekle">

                    <?php foreach ($transferMeta['sutunlar'] as $sutun):
                        $col = $sutun['column_name'];
                        if ($col === $transferMeta['pk'] && !isset($transferMeta['fks'][$col])) continue;
                        $tip = $sutun['data_type'];
                        $zorunlu = ($sutun['is_nullable'] === 'NO' && !otomatikDegerUretiyorMu($sutun)) ? 'required' : '';
                        $fkBilgi = $transferMeta['fks'][$col] ?? null;
                        $checkSecenekler = $transferMeta['checks'][$col] ?? null;
                    ?>
                        <div class="col-md-3">
                            <label class="form-label"><?= h(sutunEtiketi($col)) ?></label>

                            <?php if ($col === 'oyuncu_no' || ($fkBilgi && $fkBilgi['tablo'] === 'Oyuncular')): ?>
                                <select name="<?= h($col) ?>" id="transferOyuncuSecimi" class="form-select" <?= $zorunlu ?>>
                                    <?php foreach ($oyuncular as $o):
                                        $oId = (int)$o[$oyuncuPkKolonu];
                                        $tamAd = trim(($o[$adKolonu] ?? '') . ' ' . ($o[$soyadKolonu] ?? ''));
                                        $forma = $formaKolonu ? '#' . ($o[$formaKolonu] ?? $oId) . ' ' : '';
                                    ?>
                                        <option value="<?= $oId ?>"
                                                data-takim-no="<?= h($o['takim_no'] ?? '') ?>"
                                                data-oyuncu-ad="<?= h($tamAd) ?>">
                                            <?= h($forma . $tamAd . ' (' . ($o['takim_adi'] ?? 'Kulüpsüz') . ')') ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>

                            <?php elseif ($col === $eskiTakimKolonu): ?>
                                <select name="<?= h($col) ?>" id="eskiTakimSecimi" class="form-select" <?= $zorunlu ?>>
                                    <option value="">-- Serbest / Kulüpsüz --</option>
                                    <?php foreach ($takimlar as $t): ?>
                                        <option value="<?= (int)$t['takim_no'] ?>"><?= h($t['adi']) ?></option>
                                    <?php endforeach; ?>
                                </select>

                            <?php elseif ($col === $yeniTakimKolonu || ($fkBilgi && $fkBilgi['tablo'] === 'Takimlar')): ?>
                                <select name="<?= h($col) ?>" id="yeniTakimSecimi" class="form-select" <?= $zorunlu ?>>
                                    <?php foreach ($takimlar as $t): ?>
                                        <option value="<?= (int)$t['takim_no'] ?>"><?= h($t['adi']) ?></option>
                                    <?php endforeach; ?>
                                </select>

                            <?php elseif (!empty($checkSecenekler)): ?>
                                <select name="<?= h($col) ?>" class="form-select" <?= $zorunlu ?>>
                                    <?php foreach ($checkSecenekler as $sec): ?>
                                        <option value="<?= h($sec) ?>"><?= h(mb_convert_case($sec, MB_CASE_TITLE, 'UTF-8')) ?></option>
                                    <?php endforeach; ?>
                                </select>

                            <?php elseif ($tip === 'boolean'): ?>
                                <select name="<?= h($col) ?>" class="form-select">
                                    <option value="false">Hayır (Kalıcı)</option>
                                    <option value="true">Evet (Kiralık)</option>
                                </select>

                            <?php elseif ($tip === 'date'): ?>
                                <input type="date" name="<?= h($col) ?>" value="<?= date('Y-m-d') ?>" class="form-control" <?= $zorunlu ?>>

                            <?php elseif (in_array($tip, ['integer', 'bigint', 'smallint', 'numeric', 'decimal', 'real', 'double precision'], true)): ?>
                                <input type="number" step="any" min="0" name="<?= h($col) ?>" id="<?= $col === $bedelKolonu ? 'transferBedelInput' : '' ?>" value="0" class="form-control" <?= $zorunlu ?>>

                            <?php else: ?>
                                <input type="text" name="<?= h($col) ?>" class="form-control" <?= $zorunlu ?>>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>

                    <div class="col-md-3 text-md-end">
                        <button type="submit" class="btn btn-primary w-100">
                            <i class="bi bi-check2 me-1"></i> Transferi Onayla
                        </button>
                    </div>
                </form>
            </div>
        </div>
    <?php endif; ?>

    <!-- BENTO ÖZET KARTLARI -->
    <div class="row g-3 mb-4">
        <div class="col-md-4">
            <div class="bento-stat">
                <div>
                    <div class="bento-stat-label">Toplam Transfer</div>
                    <div class="bento-stat-value"><?= count($transferKayitlari) ?></div>
                </div>
                <div class="bento-icon-box bento-icon-sage"><i class="bi bi-arrow-left-right"></i></div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="bento-stat">
                <div>
                    <div class="bento-stat-label">Toplam Bonservis Hacmi</div>
                    <div class="bento-stat-value" style="font-size: 1.35rem;">
                        <?= $bedelKolonu !== null ? number_format($toplamBonservis, 0, ',', '.') . ' €' : count($takimlar) . ' Kulüp' ?>
                    </div>
                </div>
                <div class="bento-icon-box bento-icon-blush"><i class="bi bi-cash-coin"></i></div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="bento-stat">
                <div>
                    <div class="bento-stat-label">En Yüksek Transfer</div>
                    <div class="bento-stat-value" style="font-size: 1.2rem;">
                        <?php if ($rekorTransfer && $rekorBedel > 0 && isset($oyuncuHaritasi[(int)($rekorTransfer['oyuncu_no'] ?? 0)])): ?>
                            <?= h($oyuncuHaritasi[(int)$rekorTransfer['oyuncu_no']]['tam_ad']) ?>
                            <span class="badge bg-primary ms-1"><?= paraFormatla($rekorBedel) ?></span>
                        <?php else: ?>
                            <span class="fs-6 fw-normal text-muted">Henüz bedelli transfer yok</span>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="bento-icon-box bento-icon-sage"><i class="bi bi-gem"></i></div>
            </div>
        </div>
    </div>

    <!-- TRANSFER GEÇMİŞİ TABLOSU VE CANLI ARAMA -->
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3 mt-4">
        <div class="d-flex align-items-center gap-2">
            <h5 class="fw-bold mb-0" style="font-family: 'Outfit', sans-serif; font-size: 1.35rem;">
                <i class="bi bi-journal-text me-2 text-primary"></i>Tüm Transfer Kayıtları
            </h5>
            <span id="transferCanliSayac" class="badge bg-primary"><?= count($transferKayitlari) ?> Kayıt</span>
        </div>

        <div class="input-group input-group-sm" style="max-width: 320px;">
            <span class="input-group-text bg-white"><i class="bi bi-search text-muted"></i></span>
            <input type="text"
                   class="form-control"
                   placeholder="Futbolcu, kulüp veya tür ara..."
                   data-live-search
                   data-target="#transferTabloGovde"
                   data-count-target="#transferCanliSayac">
        </div>
    </div>

    <?php if ($transferMeta): ?>
        <div class="card">
            <div class="table-responsive">
                <table class="table table-hover align-middle">
                    <thead class="table-dark">
                        <tr>
                            <?php foreach ($transferMeta['sutun_adlari'] as $col):
                                if ($col === $transferMeta['pk'] && !isset($transferMeta['fks'][$col])) continue;
                            ?>
                                <th><?= h(sutunEtiketi($col)) ?></th>
                            <?php endforeach; ?>
                            <th class="text-end">İşlem</th>
                        </tr>
                    </thead>
                    <tbody id="transferTabloGovde">
                        <?php if (empty($transferKayitlari)): ?>
                            <tr>
                                <td colspan="<?= count($transferMeta['sutun_adlari']) ?>" class="text-center text-muted py-4 small">
                                    Kayıtlı transfer hareketi bulunmuyor.
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($transferKayitlari as $satir): ?>
                                <tr data-search-item>
                                    <?php foreach ($transferMeta['sutun_adlari'] as $col):
                                        if ($col === $transferMeta['pk'] && !isset($transferMeta['fks'][$col])) continue;
                                        $val = $satir[$col] ?? null;
                                    ?>
                                        <td>
                                            <?php if ($col === 'oyuncu_no' && $val !== null && isset($oyuncuHaritasi[(int)$val])): ?>
                                                <div class="fw-bold"><?= h($oyuncuHaritasi[(int)$val]['tam_ad']) ?></div>
                                                <div class="text-muted" style="font-size: 0.72rem;"><?= h($oyuncuHaritasi[(int)$val]['mevki']) ?></div>

                                            <?php elseif ($col === $eskiTakimKolonu): ?>
                                                <?php $kAd = ($val !== null && isset($takimHaritasi[(int)$val])) ? $takimHaritasi[(int)$val] : 'Serbest'; ?>
                                                <div class="d-inline-flex align-items-center gap-2">
                                                    <span class="team-monogram m-0" style="width: 28px; height: 28px; font-size: 0.7rem; border-radius: 8px; opacity: 0.75;">
                                                        <?= h(takimKisaltma($kAd)) ?>
                                                    </span>
                                                    <span class="fw-semibold text-muted"><?= h($kAd) ?></span>
                                                </div>

                                            <?php elseif ($col === $yeniTakimKolonu): ?>
                                                <?php $yAd = ($val !== null && isset($takimHaritasi[(int)$val])) ? $takimHaritasi[(int)$val] : '-'; ?>
                                                <div class="d-inline-flex align-items-center gap-2">
                                                    <span class="team-monogram m-0 away" style="width: 28px; height: 28px; font-size: 0.7rem; border-radius: 8px;">
                                                        <?= h(takimKisaltma($yAd)) ?>
                                                    </span>
                                                    <span class="fw-bold"><?= h($yAd) ?></span>
                                                </div>

                                            <?php elseif ($col === $bedelKolonu): ?>
                                                <span class="score-pill" style="padding: 0.22rem 0.65rem; font-size: 0.82rem;">
                                                    <?= h(paraFormatla((float)($val ?? 0))) ?>
                                                </span>

                                            <?php elseif ($col === $turKolonu && $val !== null): ?>
                                                <span class="badge bg-primary"><?= h(mb_convert_case((string)$val, MB_CASE_TITLE, 'UTF-8')) ?></span>

                                            <?php else: ?>
                                                <?= h($val ?? '-') ?>
                                            <?php endif; ?>
                                        </td>
                                    <?php endforeach; ?>
                                    <td class="text-end">
                                        <form method="POST" class="d-inline" onsubmit="return confirm('Bu transfer kaydını silmek istediğine emin misin?');">
                                            <input type="hidden" name="islem" value="transfer_sil">
                                            <input type="hidden" name="kayit_pk" value="<?= h(satirPkJson($satir, $transferMeta['pk_kolonlari'])) ?>">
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

<footer class="designer-footer">
    Sima Nur Güler • Veritabanı Yönetim Sistemleri Projesi
</footer>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="app.js"></script>
</body>
</html>