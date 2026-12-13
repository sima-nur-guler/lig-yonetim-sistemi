<?php
require_once 'db.php';

$mesaj = null;
$mesajTipi = 'success';
$aktifDrawer = null;
$aktifTab = $_POST['aktif_tab'] ?? ($_GET['tab'] ?? 'antrenorler');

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
        'adi' => 'Adı',
        'ad' => 'Adı',
        'soyadi' => 'Soyadı',
        'soyad' => 'Soyadı',
        'takim_no' => 'Kulüp',
        'lig_no' => 'Lig',
        'sezon_no' => 'Sezon',
        'lig_adi' => 'Lig Adı',
        'sezon_adi' => 'Sezon Adı',
        'yil' => 'Yıl',
        'baslangic_tarihi' => 'Başlangıç',
        'bitis_tarihi' => 'Bitiş',
        'ulke' => 'Ülke',
        'seviye' => 'Kademe',
        'takim_sayisi' => 'Takım Sayısı',
        'lisans_tipi' => 'Lisans',
        'lisans' => 'Lisans',
        'gorev' => 'Görev',
        'deneyim_yili' => 'Deneyim (Yıl)',
        'dogum_tarihi' => 'Doğum Tarihi',
        'aktif_mi' => 'Durum'
    ];
    return $harita[$col] ?? mb_convert_case(str_replace('_', ' ', $col), MB_CASE_TITLE, 'UTF-8');
}

function postDegeriHazirla(array $sutun, mixed $ham): array {
    $tip = $sutun['data_type'];
    if ($tip === 'boolean') return [filter_var($ham, FILTER_VALIDATE_BOOLEAN), PDO::PARAM_BOOL];
    if (in_array($tip, ['integer', 'bigint', 'smallint'], true)) return [(int)$ham, PDO::PARAM_INT];
    return [trim((string)$ham), PDO::PARAM_STR];
}

$tumTablolar  = mevcutTablolariGetir($pdo);
$antrenorMeta = tabloMetaHazirla($pdo, in_array('Antrenorler', $tumTablolar, true) ? 'Antrenorler' : null);
$ligMeta      = tabloMetaHazirla($pdo, in_array('Ligler', $tumTablolar, true) ? 'Ligler' : null);
$sezonMeta    = tabloMetaHazirla($pdo, in_array('Sezonlar', $tumTablolar, true) ? 'Sezonlar' : null);

// POST İŞLEMLERİ
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $islem = $_POST['islem'] ?? '';

    $harita = [
        'antrenor' => ['meta' => $antrenorMeta, 'tab' => 'antrenorler', 'drawer' => 'yeniAntrenorPaneli', 'ad' => 'Teknik direktör / antrenör'],
        'lig'      => ['meta' => $ligMeta,      'tab' => 'lig_sezon',   'drawer' => 'yeniLigPaneli',      'ad' => 'Lig organizasyonu'],
        'sezon'    => ['meta' => $sezonMeta,    'tab' => 'lig_sezon',   'drawer' => 'yeniSezonPaneli',    'ad' => 'Sezon kaydı']
    ];

    try {
        foreach ($harita as $onek => $cfg) {
            $meta = $cfg['meta'];
            if (!$meta) continue;

            if ($islem === $onek . '_ekle') {
                $aktifTab = $cfg['tab'];
                $aktifDrawer = $cfg['drawer'];
                $kolonlar = [];
                $paramlar = [];
                $degerler = [];

                foreach ($meta['sutunlar'] as $sutun) {
                    $col = $sutun['column_name'];
                    $bosOlabilir = ($sutun['is_nullable'] === 'YES');

                    if ($col === $meta['pk']) {
                        if (!otomatikDegerUretiyorMu($sutun)) {
                            $yeniId = (int)$pdo->query('SELECT COALESCE(MAX("' . $col . '"), 0) + 1 FROM "' . $meta['tablo'] . '"')->fetchColumn();
                            $kolonlar[] = '"' . $col . '"';
                            $paramlar[] = ':' . $col;
                            $degerler[':' . $col] = [$yeniId, PDO::PARAM_INT];
                        }
                        continue;
                    }

                    $ham = $_POST[$col] ?? null;
                    if ($ham === '' || $ham === null) {
                        if ($bosOlabilir) {
                            $kolonlar[] = '"' . $col . '"';
                            $paramlar[] = ':' . $col;
                            $degerler[':' . $col] = [null, PDO::PARAM_NULL];
                        }
                        continue;
                    }

                    $kolonlar[] = '"' . $col . '"';
                    $paramlar[] = ':' . $col;
                    $degerler[':' . $col] = postDegeriHazirla($sutun, $ham);
                }

                $sql = 'INSERT INTO "' . $meta['tablo'] . '" (' . implode(', ', $kolonlar) . ') VALUES (' . implode(', ', $paramlar) . ')';
                $stmt = $pdo->prepare($sql);
                foreach ($degerler as $k => [$v, $t]) {
                    $stmt->bindValue($k, $v, $t);
                }
                $stmt->execute();

                $aktifDrawer = null;
                $mesaj = $cfg['ad'] . " sisteme eklendi.";
                break;
            }

            if ($islem === $onek . '_guncelle') {
                $aktifTab = $cfg['tab'];
                $pkDeger = (int)$_POST['kayit_id'];
                $setParcalar = [];
                $degerler = [':pk_id' => [$pkDeger, PDO::PARAM_INT]];

                foreach ($meta['sutunlar'] as $sutun) {
                    $col = $sutun['column_name'];
                    if ($col === $meta['pk']) continue;
                    $bosOlabilir = ($sutun['is_nullable'] === 'YES');
                    $ham = $_POST[$col] ?? null;

                    if ($ham === '' || $ham === null) {
                        if ($bosOlabilir) {
                            $setParcalar[] = '"' . $col . '" = :' . $col;
                            $degerler[':' . $col] = [null, PDO::PARAM_NULL];
                        }
                        continue;
                    }

                    $setParcalar[] = '"' . $col . '" = :' . $col;
                    $degerler[':' . $col] = postDegeriHazirla($sutun, $ham);
                }

                if (!empty($setParcalar)) {
                    $sql = 'UPDATE "' . $meta['tablo'] . '" SET ' . implode(', ', $setParcalar) . ' WHERE "' . $meta['pk'] . '" = :pk_id';
                    $stmt = $pdo->prepare($sql);
                    foreach ($degerler as $k => [$v, $t]) {
                        $stmt->bindValue($k, $v, $t);
                    }
                    $stmt->execute();
                    $mesaj = $cfg['ad'] . " güncellendi.";
                }
                break;
            }

            if ($islem === $onek . '_sil') {
                $aktifTab = $cfg['tab'];
                $stmt = $pdo->prepare('DELETE FROM "' . $meta['tablo'] . '" WHERE "' . $meta['pk'] . '" = :id');
                $stmt->execute([':id' => (int)$_POST['kayit_id']]);
                $mesaj = $cfg['ad'] . " silindi.";
                break;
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
$takimHaritasi = [];
foreach ($pdo->query('SELECT takim_no, adi FROM "Takimlar" ORDER BY adi ASC')->fetchAll(PDO::FETCH_ASSOC) as $t) {
    $takimHaritasi[(int)$t['takim_no']] = $t['adi'];
}

$ligler = $ligMeta ? $pdo->query('SELECT * FROM "Ligler" ORDER BY "' . $ligMeta['pk'] . '" ASC')->fetchAll(PDO::FETCH_ASSOC) : [];
$ligHaritasi = [];
if ($ligMeta) {
    $ligAdCol = in_array('lig_adi', $ligMeta['sutun_adlari'], true) ? 'lig_adi' : (in_array('adi', $ligMeta['sutun_adlari'], true) ? 'adi' : ($ligMeta['sutun_adlari'][1] ?? 'lig_adi'));
    foreach ($ligler as $l) {
        $ligHaritasi[(int)$l[$ligMeta['pk']]] = $l[$ligAdCol] ?? ('Lig #' . $l[$ligMeta['pk']]);
    }
}

$sezonlar = $sezonMeta ? $pdo->query('SELECT * FROM "Sezonlar" ORDER BY "' . $sezonMeta['pk'] . '" DESC')->fetchAll(PDO::FETCH_ASSOC) : [];
$antrenorler = $antrenorMeta ? $pdo->query('SELECT * FROM "Antrenorler" ORDER BY "' . $antrenorMeta['pk'] . '" ASC')->fetchAll(PDO::FETCH_ASSOC) : [];

function formAlaniCiz(array $sutun, array $meta, array $takimHaritasi, array $ligHaritasi, string $idOnEki = ''): void {
    $col = $sutun['column_name'];
    $tip = $sutun['data_type'];
    $zorunlu = ($sutun['is_nullable'] === 'NO' && !otomatikDegerUretiyorMu($sutun)) ? 'required' : '';
    $fkTablo = $meta['fks'][$col]['tablo'] ?? null;
    $checks = $meta['checks'][$col] ?? null;
    $idAttr = $idOnEki !== '' ? ' id="' . h($idOnEki . $col) . '"' : '';
    ?>
    <div class="col-md-3">
        <label class="form-label"><?= h(sutunEtiketi($col)) ?></label>
        <?php if ($col === 'takim_no' || $fkTablo === 'Takimlar'): ?>
            <select name="<?= h($col) ?>"<?= $idAttr ?> class="form-select" <?= $zorunlu ?>>
                <?php if (!$zorunlu): ?><option value="">-- Kulüp Atanmadı --</option><?php endif; ?>
                <?php foreach ($takimHaritasi as $tId => $tAd): ?>
                    <option value="<?= $tId ?>"><?= h($tAd) ?></option>
                <?php endforeach; ?>
            </select>
        <?php elseif ($col === 'lig_no' || $fkTablo === 'Ligler'): ?>
            <select name="<?= h($col) ?>"<?= $idAttr ?> class="form-select" <?= $zorunlu ?>>
                <?php if (!$zorunlu): ?><option value="">-- Lig Seçilmedi --</option><?php endif; ?>
                <?php foreach ($ligHaritasi as $lId => $lAd): ?>
                    <option value="<?= $lId ?>"><?= h($lAd) ?></option>
                <?php endforeach; ?>
            </select>
        <?php elseif (!empty($checks)): ?>
            <select name="<?= h($col) ?>"<?= $idAttr ?> class="form-select" <?= $zorunlu ?>>
                <?php foreach ($checks as $sec): ?>
                    <option value="<?= h($sec) ?>"><?= h($sec) ?></option>
                <?php endforeach; ?>
            </select>
        <?php elseif ($tip === 'boolean'): ?>
            <select name="<?= h($col) ?>"<?= $idAttr ?> class="form-select">
                <option value="true">Evet / Aktif</option>
                <option value="false">Hayır / Pasif</option>
            </select>
        <?php elseif ($tip === 'date'): ?>
            <input type="date" name="<?= h($col) ?>"<?= $idAttr ?> class="form-control" <?= $zorunlu ?>>
        <?php elseif (in_array($tip, ['integer', 'bigint', 'smallint'], true)): ?>
            <input type="number" name="<?= h($col) ?>"<?= $idAttr ?> min="0" class="form-control" <?= $zorunlu ?>>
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
    <title>Lig, Sezon & Antrenör - Lig Stüdyosu</title>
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
    </style>
</head>
<body>

<?php include 'navbar.php'; ?>

<div class="studio-container pb-5">

    <!-- KOMPAKT ÜST BAŞLIK ŞERİDİ -->
    <div class="editorial-header py-3 px-4 mb-3">
        <div>
            <div class="editorial-eyebrow mb-1"><i class="bi bi-diagram-3-fill me-1"></i> Organizasyon &amp; Teknik Kadro</div>
            <h1 class="editorial-title mb-0" style="font-size: 1.75rem;">Lig, Sezon &amp; Antrenör</h1>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <?php if ($antrenorMeta): ?>
                <button class="btn btn-primary btn-sm px-3 py-2" type="button" data-bs-toggle="collapse" data-bs-target="#yeniAntrenorPaneli">
                    <i class="bi bi-plus-lg me-1"></i> Yeni Antrenör
                </button>
            <?php endif; ?>
            <?php if ($ligMeta): ?>
                <button class="btn btn-outline-light btn-sm rounded-pill px-3 py-2" type="button" data-bs-toggle="collapse" data-bs-target="#yeniLigPaneli">
                    <i class="bi bi-plus-lg me-1"></i> Yeni Lig
                </button>
            <?php endif; ?>
            <?php if ($sezonMeta): ?>
                <button class="btn btn-outline-light btn-sm rounded-pill px-3 py-2" type="button" data-bs-toggle="collapse" data-bs-target="#yeniSezonPaneli">
                    <i class="bi bi-plus-lg me-1"></i> Yeni Sezon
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
    <?php foreach ([
        ['meta' => $antrenorMeta, 'onek' => 'antrenor', 'yeniId' => 'yeniAntrenorPaneli', 'duzenleId' => 'duzenleAntrenorPaneli', 'baslik' => 'Teknik Direktör / Antrenör'],
        ['meta' => $ligMeta,      'onek' => 'lig',      'yeniId' => 'yeniLigPaneli',      'duzenleId' => 'duzenleLigPaneli',      'baslik' => 'Lig Organizasyonu'],
        ['meta' => $sezonMeta,    'onek' => 'sezon',    'yeniId' => 'yeniSezonPaneli',    'duzenleId' => 'duzenleSezonPaneli',    'baslik' => 'Sezon']
    ] as $blok):
        $m = $blok['meta'];
        if (!$m) continue;
    ?>
        <div class="collapse <?= $aktifDrawer === $blok['yeniId'] ? 'show' : '' ?>" id="<?= $blok['yeniId'] ?>">
            <div class="studio-drawer">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h6 class="fw-bold mb-0"><i class="bi bi-plus-circle me-2 text-primary"></i>Yeni <?= $blok['baslik'] ?> Kaydı</h6>
                    <button type="button" class="btn-close small" data-bs-toggle="collapse" data-bs-target="#<?= $blok['yeniId'] ?>"></button>
                </div>
                <form method="POST" class="row g-3 align-items-end">
                    <input type="hidden" name="islem" value="<?= $blok['onek'] ?>_ekle">
                    <?php foreach ($m['sutunlar'] as $sutun):
                        if ($sutun['column_name'] === $m['pk']) continue;
                        formAlaniCiz($sutun, $m, $takimHaritasi, $ligHaritasi);
                    endforeach; ?>
                    <div class="col-md-3 text-md-end">
                        <button type="submit" class="btn btn-primary w-100"><i class="bi bi-check2 me-1"></i> Kaydet</button>
                    </div>
                </form>
            </div>
        </div>

        <div class="collapse" id="<?= $blok['duzenleId'] ?>">
            <div class="studio-drawer" style="border-left: 4px solid #2d6a4f;">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h6 class="fw-bold mb-0"><i class="bi bi-pencil-square me-2 text-primary"></i><?= $blok['baslik'] ?> Bilgilerini Güncelle</h6>
                    <button type="button" class="btn-close small" data-bs-toggle="collapse" data-bs-target="#<?= $blok['duzenleId'] ?>"></button>
                </div>
                <form method="POST" class="row g-3 align-items-end">
                    <input type="hidden" name="islem" value="<?= $blok['onek'] ?>_guncelle">
                    <input type="hidden" name="kayit_id" id="edit_<?= $blok['onek'] ?>_id">
                    <?php foreach ($m['sutunlar'] as $sutun):
                        if ($sutun['column_name'] === $m['pk']) continue;
                        formAlaniCiz($sutun, $m, $takimHaritasi, $ligHaritasi, 'edit_' . $blok['onek'] . '_');
                    endforeach; ?>
                    <div class="col-md-3 text-md-end">
                        <button type="submit" class="btn btn-primary w-100"><i class="bi bi-check2-all me-1"></i> Güncelle</button>
                    </div>
                </form>
            </div>
        </div>
    <?php endforeach; ?>

    <!-- SEKMELER -->
    <ul class="nav nav-pills studio-pills gap-2 mb-4" role="tablist">
        <li class="nav-item" role="presentation">
            <button class="nav-link <?= $aktifTab === 'antrenorler' ? 'active' : '' ?>"
                    data-bs-toggle="pill"
                    data-bs-target="#tab-antrenorler"
                    type="button"
                    role="tab">
                <i class="bi bi-person-workspace me-1"></i> Teknik Kadro (Antrenörler)
                <span class="badge bg-secondary ms-1"><?= count($antrenorler) ?></span>
            </button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link <?= $aktifTab === 'lig_sezon' ? 'active' : '' ?>"
                    data-bs-toggle="pill"
                    data-bs-target="#tab-lig-sezon"
                    type="button"
                    role="tab">
                <i class="bi bi-trophy me-1"></i> Lig &amp; Sezon Tanımları
                <span class="badge bg-secondary ms-1"><?= count($ligler) + count($sezonlar) ?></span>
            </button>
        </li>
    </ul>

    <div class="tab-content">

        <!-- SEKME 1: ANTRENÖRLER -->
        <div class="tab-pane fade <?= $aktifTab === 'antrenorler' ? 'show active' : '' ?>" id="tab-antrenorler" role="tabpanel">
            <?php if ($antrenorMeta): ?>
                <div class="card">
                    <div class="card-header bg-white py-3 d-flex flex-wrap justify-content-between align-items-center gap-2 border-0">
                        <span class="fw-bold">Teknik Direktörler &amp; Antrenörler</span>
                        <div class="input-group input-group-sm" style="max-width: 260px;">
                            <span class="input-group-text bg-light border-0"><i class="bi bi-search text-muted"></i></span>
                            <input type="text" class="form-control bg-light border-0" placeholder="Antrenör veya kulüp ara..." data-live-search data-target="#antrenorTabloGovde">
                        </div>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead class="table-dark">
                                <tr>
                                    <?php foreach ($antrenorMeta['sutun_adlari'] as $col):
                                        if ($col === $antrenorMeta['pk']) continue;
                                    ?>
                                        <th class="text-nowrap"><?= h(sutunEtiketi($col)) ?></th>
                                    <?php endforeach; ?>
                                    <th class="text-end text-nowrap">İşlem</th>
                                </tr>
                            </thead>
                            <tbody id="antrenorTabloGovde">
                                <?php if (empty($antrenorler)): ?>
                                    <tr><td colspan="<?= count($antrenorMeta['sutun_adlari']) ?>" class="text-center text-muted py-4 small">Kayıtlı antrenör bulunmuyor.</td></tr>
                                <?php else: ?>
                                    <?php foreach ($antrenorler as $ant):
                                        $aId = (int)$ant[$antrenorMeta['pk']];
                                    ?>
                                        <tr data-search-item>
                                            <?php foreach ($antrenorMeta['sutun_adlari'] as $col):
                                                if ($col === $antrenorMeta['pk']) continue;
                                                $val = $ant[$col] ?? null;
                                            ?>
                                                <td>
                                                    <?php if ($col === 'takim_no' && $val !== null && isset($takimHaritasi[(int)$val])): ?>
                                                        <span class="badge bg-primary"><?= h($takimHaritasi[(int)$val]) ?></span>
                                                    <?php elseif ($col === 'adi' || $col === 'soyadi'): ?>
                                                        <span class="fw-bold"><?= h($val ?? '-') ?></span>
                                                    <?php else: ?>
                                                        <?= h($val ?? '-') ?>
                                                    <?php endif; ?>
                                                </td>
                                            <?php endforeach; ?>
                                            <td class="text-end text-nowrap">
                                                <button type="button"
                                                        class="btn btn-soft btn-sm me-1"
                                                        onclick='StudioEditor.ac("duzenleAntrenorPaneli", <?= json_encode($ant, JSON_UNESCAPED_UNICODE) ?>, "edit_antrenor_", "edit_antrenor_id", <?= $aId ?>)'>
                                                    <i class="bi bi-pencil-square me-1"></i>Düzenle
                                                </button>
                                                <form method="POST" class="d-inline" onsubmit="return confirm('Bu antrenör kaydını silmek istediğine emin misin?');">
                                                    <input type="hidden" name="islem" value="antrenor_sil">
                                                    <input type="hidden" name="kayit_id" value="<?= $aId ?>">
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

        <!-- SEKME 2: LİGLER & SEZONLAR -->
        <div class="tab-pane fade <?= $aktifTab === 'lig_sezon' ? 'show active' : '' ?>" id="tab-lig-sezon" role="tabpanel">
            <div class="row g-4">
                <?php if ($ligMeta): ?>
                    <div class="col-lg-6">
                        <div class="card">
                            <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center border-0">
                                <span class="fw-bold"><i class="bi bi-trophy me-2 text-primary"></i>Ligler</span>
                                <span class="badge bg-primary"><?= count($ligler) ?></span>
                            </div>
                            <div class="table-responsive">
                                <table class="table table-hover align-middle mb-0">
                                    <thead class="table-dark">
                                        <tr>
                                            <?php foreach ($ligMeta['sutun_adlari'] as $col):
                                                if ($col === $ligMeta['pk']) continue;
                                            ?>
                                                <th class="text-nowrap"><?= h(sutunEtiketi($col)) ?></th>
                                            <?php endforeach; ?>
                                            <th class="text-end text-nowrap">İşlem</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php if (empty($ligler)): ?>
                                            <tr><td colspan="<?= count($ligMeta['sutun_adlari']) ?>" class="text-center text-muted py-4 small">Kayıtlı lig bulunmuyor.</td></tr>
                                        <?php else: ?>
                                            <?php foreach ($ligler as $lg):
                                                $lId = (int)$lg[$ligMeta['pk']];
                                            ?>
                                                <tr>
                                                    <?php foreach ($ligMeta['sutun_adlari'] as $col):
                                                        if ($col === $ligMeta['pk']) continue;
                                                    ?>
                                                        <td class="fw-semibold"><?= h($lg[$col] ?? '-') ?></td>
                                                    <?php endforeach; ?>
                                                    <td class="text-end text-nowrap">
                                                        <button type="button"
                                                                class="btn btn-soft btn-sm me-1"
                                                                onclick='StudioEditor.ac("duzenleLigPaneli", <?= json_encode($lg, JSON_UNESCAPED_UNICODE) ?>, "edit_lig_", "edit_lig_id", <?= $lId ?>)'>
                                                            <i class="bi bi-pencil-square"></i>
                                                        </button>
                                                        <form method="POST" class="d-inline" onsubmit="return confirm('Bu ligi silmek istediğine emin misin?');">
                                                            <input type="hidden" name="islem" value="lig_sil">
                                                            <input type="hidden" name="kayit_id" value="<?= $lId ?>">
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
                    </div>
                <?php endif; ?>

                <?php if ($sezonMeta): ?>
                    <div class="col-lg-6">
                        <div class="card">
                            <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center border-0">
                                <span class="fw-bold"><i class="bi bi-calendar-range me-2 text-primary"></i>Sezonlar</span>
                                <span class="badge bg-primary"><?= count($sezonlar) ?></span>
                            </div>
                            <div class="table-responsive">
                                <table class="table table-hover align-middle mb-0">
                                    <thead class="table-dark">
                                        <tr>
                                            <?php foreach ($sezonMeta['sutun_adlari'] as $col):
                                                if ($col === $sezonMeta['pk']) continue;
                                            ?>
                                                <th class="text-nowrap"><?= h(sutunEtiketi($col)) ?></th>
                                            <?php endforeach; ?>
                                            <th class="text-end text-nowrap">İşlem</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php if (empty($sezonlar)): ?>
                                            <tr><td colspan="<?= count($sezonMeta['sutun_adlari']) ?>" class="text-center text-muted py-4 small">Kayıtlı sezon bulunmuyor.</td></tr>
                                        <?php else: ?>
                                            <?php foreach ($sezonlar as $sz):
                                                $sId = (int)$sz[$sezonMeta['pk']];
                                            ?>
                                                <tr>
                                                    <?php foreach ($sezonMeta['sutun_adlari'] as $col):
                                                        if ($col === $sezonMeta['pk']) continue;
                                                        $val = $sz[$col] ?? null;
                                                    ?>
                                                        <td>
                                                            <?php if ($col === 'lig_no' && $val !== null && isset($ligHaritasi[(int)$val])): ?>
                                                                <span class="badge bg-secondary"><?= h($ligHaritasi[(int)$val]) ?></span>
                                                            <?php elseif (is_bool($val) || $val === 't' || $val === 'f'): ?>
                                                                <?php $aktif = ($val === true || $val === 't'); ?>
                                                                <span class="badge <?= $aktif ? 'bg-primary' : 'bg-secondary' ?>"><?= $aktif ? 'Aktif' : 'Tamamlandı' ?></span>
                                                            <?php else: ?>
                                                                <span class="fw-semibold"><?= h($val ?? '-') ?></span>
                                                            <?php endif; ?>
                                                        </td>
                                                    <?php endforeach; ?>
                                                    <td class="text-end text-nowrap">
                                                        <button type="button"
                                                                class="btn btn-soft btn-sm me-1"
                                                                onclick='StudioEditor.ac("duzenleSezonPaneli", <?= json_encode($sz, JSON_UNESCAPED_UNICODE) ?>, "edit_sezon_", "edit_sezon_id", <?= $sId ?>)'>
                                                            <i class="bi bi-pencil-square"></i>
                                                        </button>
                                                        <form method="POST" class="d-inline" onsubmit="return confirm('Bu sezonu silmek istediğine emin misin?');">
                                                            <input type="hidden" name="islem" value="sezon_sil">
                                                            <input type="hidden" name="kayit_id" value="<?= $sId ?>">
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
                    </div>
                <?php endif; ?>
            </div>
        </div>

    </div>
</div>

<footer class="designer-footer">
    Sima Nur Güler • Veritabanı Yönetim Sistemleri Projesi
</footer>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="app.js"></script>
</body>
</html>