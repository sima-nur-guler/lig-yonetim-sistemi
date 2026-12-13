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

function tabloPkGetir(PDO $pdo, string $tabloAdi, array $sutunlar): string {
    $stmt = $pdo->prepare("
        SELECT a.attname
        FROM pg_constraint c
        JOIN pg_class cl ON c.conrelid = cl.oid
        JOIN pg_attribute a ON a.attrelid = c.conrelid AND a.attnum = ANY(c.conkey)
        WHERE c.contype = 'p' AND cl.relname = :tablo
        LIMIT 1
    ");
    $stmt->execute([':tablo' => $tabloAdi]);
    $pk = $stmt->fetchColumn();
    return $pk ? (string)$pk : ($sutunlar[0]['column_name'] ?? 'mac_no');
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
            $harita[$yerel[0]] = $row['hedef_tablo'];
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
        'ev_sahibi_takim_no' => 'Ev Sahibi Kulüp',
        'deplasman_takim_no' => 'Deplasman Kulübü',
        'stadyum_no' => 'Stadyum',
        'tarih' => 'Maç Tarihi',
        'mac_tarihi' => 'Maç Tarihi',
        'saat' => 'Başlama Saati',
        'hafta' => 'Hafta',
        'ev_sahibi_gol' => 'Ev Sahibi Gol',
        'ev_gol' => 'Ev Sahibi Gol',
        'deplasman_gol' => 'Deplasman Gol',
        'dep_gol' => 'Deplasman Gol',
        'durum' => 'Maç Durumu',
        'hakem_no' => 'Orta Hakem (Opsiyonel)'
    ];
    return $harita[$col] ?? mb_convert_case(str_replace('_', ' ', $col), MB_CASE_TITLE, 'UTF-8');
}

$tumTablolar  = mevcutTablolariGetir($pdo);
$stadyumTablo = tabloBul($tumTablolar, ['Stadyum', 'Saha']);
$hakemTablo   = tabloBul($tumTablolar, ['Hakem']);

$macSutunlar    = tabloSutunlariGetir($pdo, 'Maclar');
$macSutunAdlari = array_column($macSutunlar, 'column_name');
$macPk          = tabloPkGetir($pdo, 'Maclar', $macSutunlar);
$macFks         = tabloFkHaritasiGetir($pdo, 'Maclar');
$macChecks      = tabloCheckSecenekleriGetir($pdo, 'Maclar');

$takimFkList = [];
$stadKolonu  = null;
$hakemKolonu = null;
foreach ($macFks as $kol => $hedef) {
    if ($hedef === 'Takimlar') $takimFkList[] = $kol;
    elseif ($stadyumTablo && $hedef === $stadyumTablo) $stadKolonu = $kol;
    elseif ($hakemTablo && $hedef === $hakemTablo) $hakemKolonu = $kol;
}
$evKolonu  = $takimFkList[0] ?? 'ev_sahibi_takim_no';
$depKolonu = $takimFkList[1] ?? 'deplasman_takim_no';

$tarihKolonu = in_array('tarih', $macSutunAdlari, true) ? 'tarih' : 'mac_tarihi';
$evGolKolonu = null;
$depGolKolonu = null;
foreach ($macSutunAdlari as $col) {
    if ($evGolKolonu === null && preg_match('/(ev.*gol|ev.*skor)/i', $col)) $evGolKolonu = $col;
    if ($depGolKolonu === null && preg_match('/(dep.*gol|dep.*skor)/i', $col)) $depGolKolonu = $col;
}

// POST İŞLEMLERİ (EKLE / GÜNCELLE / SİL)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $islem = $_POST['islem'] ?? '';

    try {
        if ($islem === 'mac_ekle' || $islem === 'mac_guncelle') {
            $aktifDrawer = ($islem === 'mac_ekle') ? 'yeniMacPaneli' : null;
            $evId = isset($_POST[$evKolonu]) ? (int)$_POST[$evKolonu] : 0;
            $depId = isset($_POST[$depKolonu]) ? (int)$_POST[$depKolonu] : 0;

            if ($evId > 0 && $depId > 0 && $evId === $depId) {
                throw new RuntimeException("Ev sahibi kulüp ile deplasman kulübü aynı olamaz.");
            }

            if ($islem === 'mac_ekle') {
                $kolonlar = [];
                $paramlar = [];
                $degerler = [];

                foreach ($macSutunlar as $sutun) {
                    $col = $sutun['column_name'];
                    $tip = $sutun['data_type'];
                    $bosOlabilir = ($sutun['is_nullable'] === 'YES');

                    if ($col === $macPk) {
                        if (!otomatikDegerUretiyorMu($sutun)) {
                            $yeniId = (int)$pdo->query('SELECT COALESCE(MAX("' . $col . '"), 0) + 1 FROM "Maclar"')->fetchColumn();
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
                    if (in_array($tip, ['integer', 'bigint', 'smallint'], true)) {
                        $degerler[':' . $col] = [(int)$ham, PDO::PARAM_INT];
                    } else {
                        $degerler[':' . $col] = [trim((string)$ham), PDO::PARAM_STR];
                    }
                }

                $sql = 'INSERT INTO "Maclar" (' . implode(', ', $kolonlar) . ') VALUES (' . implode(', ', $paramlar) . ')';
                $stmt = $pdo->prepare($sql);
                foreach ($degerler as $k => [$v, $t]) {
                    $stmt->bindValue($k, $v, $t);
                }
                $stmt->execute();

                $aktifDrawer = null;
                $mesaj = "Karşılaşma fikstüre eklendi.";
            } else {
                $macId = (int)$_POST['kayit_id'];
                $setParcalar = [];
                $degerler = [':pk_id' => [$macId, PDO::PARAM_INT]];

                foreach ($macSutunlar as $sutun) {
                    $col = $sutun['column_name'];
                    if ($col === $macPk) continue;
                    $tip = $sutun['data_type'];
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
                    if (in_array($tip, ['integer', 'bigint', 'smallint'], true)) {
                        $degerler[':' . $col] = [(int)$ham, PDO::PARAM_INT];
                    } else {
                        $degerler[':' . $col] = [trim((string)$ham), PDO::PARAM_STR];
                    }
                }

                if (!empty($setParcalar)) {
                    $sql = 'UPDATE "Maclar" SET ' . implode(', ', $setParcalar) . ' WHERE "' . $macPk . '" = :pk_id';
                    $stmt = $pdo->prepare($sql);
                    foreach ($degerler as $k => [$v, $t]) {
                        $stmt->bindValue($k, $v, $t);
                    }
                    $stmt->execute();
                    $mesaj = "Karşılaşma bilgileri ve skoru güncellendi.";
                }
            }
        } elseif ($islem === 'mac_sil') {
            $stmt = $pdo->prepare('DELETE FROM "Maclar" WHERE "' . $macPk . '" = :id');
            $stmt->execute([':id' => (int)$_POST['kayit_id']]);
            $mesaj = "Karşılaşma fikstürden silindi.";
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

$stadyumHaritasi = [];
if ($stadyumTablo) {
    $sSutunlar = tabloSutunlariGetir($pdo, $stadyumTablo);
    $sAdlar = array_column($sSutunlar, 'column_name');
    $sPk = tabloPkGetir($pdo, $stadyumTablo, $sSutunlar);
    $sAdCol = in_array('stadyum_adi', $sAdlar, true) ? 'stadyum_adi' : (in_array('adi', $sAdlar, true) ? 'adi' : ($sAdlar[1] ?? 'stadyum_adi'));
    foreach ($pdo->query('SELECT * FROM "' . $stadyumTablo . '" ORDER BY "' . $sAdCol . '" ASC')->fetchAll(PDO::FETCH_ASSOC) as $s) {
        $stadyumHaritasi[(int)$s[$sPk]] = $s[$sAdCol] ?? ('Stadyum #' . $s[$sPk]);
    }
}

$hakemHaritasi = [];
if ($hakemTablo) {
    $hSutunlar = tabloSutunlariGetir($pdo, $hakemTablo);
    $hAdlar = array_column($hSutunlar, 'column_name');
    $hPk = tabloPkGetir($pdo, $hakemTablo, $hSutunlar);
    $hAd = in_array('adi', $hAdlar, true) ? 'adi' : 'ad';
    $hSoyad = in_array('soyadi', $hAdlar, true) ? 'soyadi' : 'soyad';
    foreach ($pdo->query('SELECT * FROM "' . $hakemTablo . '" ORDER BY "' . $hAd . '" ASC')->fetchAll(PDO::FETCH_ASSOC) as $hk) {
        $hakemHaritasi[(int)$hk[$hPk]] = trim(($hk[$hAd] ?? '') . ' ' . ($hk[$hSoyad] ?? ''));
    }
}

$orderCol = in_array($tarihKolonu, $macSutunAdlari, true) ? 'm."' . $tarihKolonu . '" DESC, m."' . $macPk . '" DESC' : 'm."' . $macPk . '" DESC';
$maclar = $pdo->query('
    SELECT m.*, t1.adi AS ev_adi, t2.adi AS dep_adi
    FROM "Maclar" m
    LEFT JOIN "Takimlar" t1 ON m."' . $evKolonu . '" = t1.takim_no
    LEFT JOIN "Takimlar" t2 ON m."' . $depKolonu . '" = t2.takim_no
    ORDER BY ' . $orderCol
)->fetchAll(PDO::FETCH_ASSOC);

$tamamlananSayisi = 0;
$toplamGol = 0;
foreach ($maclar as $m) {
    $evG = ($evGolKolonu && $m[$evGolKolonu] !== null) ? (int)$m[$evGolKolonu] : null;
    $depG = ($depGolKolonu && $m[$depGolKolonu] !== null) ? (int)$m[$depGolKolonu] : null;
    if ($evG !== null && $depG !== null) {
        $tamamlananSayisi++;
        $toplamGol += ($evG + $depG);
    }
}

function takimKisaltma(string $ad): string {
    $temiz = mb_strtoupper(trim($ad), 'UTF-8');
    if (str_starts_with($temiz, 'BEŞ')) return 'BJK';
    if (str_starts_with($temiz, 'FEN')) return 'FB';
    if (str_starts_with($temiz, 'GAL')) return 'GS';
    if (str_starts_with($temiz, 'TRA')) return 'TS';
    return mb_substr($temiz, 0, 3, 'UTF-8');
}

function macFormAlaniCiz(array $sutun, string $evKolonu, string $depKolonu, ?string $stadKolonu, ?string $hakemKolonu, array $macChecks, array $takimlar, array $stadyumHaritasi, array $hakemHaritasi, string $idOnEki = ''): void {
    $col = $sutun['column_name'];
    $tip = $sutun['data_type'];
    $zorunlu = ($sutun['is_nullable'] === 'NO' && !otomatikDegerUretiyorMu($sutun)) ? 'required' : '';
    $idAttr = $idOnEki !== '' ? ' id="' . h($idOnEki . $col) . '"' : '';
    ?>
    <div class="col-md-3">
        <label class="form-label"><?= h(sutunEtiketi($col)) ?></label>
        <?php if ($col === $evKolonu || $col === $depKolonu): ?>
            <select name="<?= h($col) ?>"<?= $idAttr ?> class="form-select" <?= $zorunlu ?>>
                <?php foreach ($takimlar as $t): ?>
                    <option value="<?= (int)$t['takim_no'] ?>"><?= h($t['adi']) ?></option>
                <?php endforeach; ?>
            </select>
        <?php elseif ($stadKolonu && $col === $stadKolonu): ?>
            <select name="<?= h($col) ?>"<?= $idAttr ?> class="form-select" <?= $zorunlu ?>>
                <option value="">-- Stadyum Seçilmedi --</option>
                <?php foreach ($stadyumHaritasi as $sId => $sAd): ?>
                    <option value="<?= $sId ?>"><?= h($sAd) ?></option>
                <?php endforeach; ?>
            </select>
        <?php elseif ($hakemKolonu && $col === $hakemKolonu): ?>
            <select name="<?= h($col) ?>"<?= $idAttr ?> class="form-select">
                <option value="">-- MHK Ataması Bekliyor --</option>
                <?php foreach ($hakemHaritasi as $hId => $hAd): ?>
                    <option value="<?= $hId ?>"><?= h($hAd) ?></option>
                <?php endforeach; ?>
            </select>
        <?php elseif (!empty($macChecks[$col])): ?>
            <select name="<?= h($col) ?>"<?= $idAttr ?> class="form-select" <?= $zorunlu ?>>
                <?php foreach ($macChecks[$col] as $sec): ?>
                    <option value="<?= h($sec) ?>"><?= h($sec) ?></option>
                <?php endforeach; ?>
            </select>
        <?php elseif ($tip === 'date'): ?>
            <input type="date" name="<?= h($col) ?>"<?= $idAttr ?> class="form-control" <?= $zorunlu ?>>
        <?php elseif ($tip === 'time without time zone'): ?>
            <input type="time" name="<?= h($col) ?>"<?= $idAttr ?> class="form-control" <?= $zorunlu ?>>
        <?php elseif (in_array($tip, ['integer', 'bigint', 'smallint'], true)): ?>
            <input type="number" name="<?= h($col) ?>"<?= $idAttr ?> min="0" placeholder="<?= $zorunlu ? '0' : 'Oynanmadıysa boş' ?>" class="form-control" <?= $zorunlu ?>>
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
    <title>Fikstür & Maçlar - Lig Stüdyosu</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link rel="stylesheet" href="style.css">
</head>
<body>

<?php include 'navbar.php'; ?>

<div class="studio-container pb-5">

    <div class="editorial-header">
        <div>
            <div class="editorial-eyebrow"><i class="bi bi-calendar2-week-fill me-1"></i> Lig Takvimi &amp; Sonuçlar</div>
            <h1 class="editorial-title">Fikstür &amp; Maçlar</h1>
            <p class="editorial-subtitle">Yeni karşılaşmalar planla, maç skorlarını güncelle ve fikstürü canlı filtrele.</p>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <a href="hakem_stadyum.php#atamaMasasi" class="btn btn-outline-light rounded-pill px-3">
                <i class="bi bi-person-badge me-1"></i> MHK Hakem Atama
            </a>
            <button class="btn btn-primary" type="button" data-bs-toggle="collapse" data-bs-target="#yeniMacPaneli">
                <i class="bi bi-plus-circle-fill me-1"></i> Yeni Maç Planla
            </button>
        </div>
    </div>

    <?php if ($mesaj): ?>
        <div class="alert alert-<?= h($mesajTipi) ?> alert-dismissible fade show mb-4" role="alert">
            <i class="bi <?= $mesajTipi === 'success' ? 'bi-check2-circle' : 'bi-exclamation-circle' ?> me-2"></i>
            <?= $mesaj ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <!-- ÇEKMECE 1: YENİ MAÇ EKLE -->
    <div class="collapse <?= $aktifDrawer === 'yeniMacPaneli' ? 'show' : '' ?>" id="yeniMacPaneli">
        <div class="studio-drawer">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h6 class="fw-bold mb-0"><i class="bi bi-calendar-plus me-2 text-primary"></i>Yeni Karşılaşma Planla</h6>
                <button type="button" class="btn-close small" data-bs-toggle="collapse" data-bs-target="#yeniMacPaneli"></button>
            </div>
            <form method="POST" class="row g-3 align-items-end">
                <input type="hidden" name="islem" value="mac_ekle">
                <?php foreach ($macSutunlar as $sutun):
                    if ($sutun['column_name'] === $macPk) continue;
                    macFormAlaniCiz($sutun, $evKolonu, $depKolonu, $stadKolonu, $hakemKolonu, $macChecks, $takimlar, $stadyumHaritasi, $hakemHaritasi);
                endforeach; ?>
                <div class="col-md-3 text-md-end">
                    <button type="submit" class="btn btn-primary w-100">
                        <i class="bi bi-check2 me-1"></i> Maçı Fikstüre Ekle
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- ÇEKMECE 2: MAÇ / SKOR GÜNCELLE -->
    <div class="collapse" id="duzenleMacPaneli">
        <div class="studio-drawer" style="border-left: 4px solid #2d6a4f;">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h6 class="fw-bold mb-0"><i class="bi bi-pencil-square me-2 text-primary"></i>Karşılaşma &amp; Skor Güncelle</h6>
                <button type="button" class="btn-close small" data-bs-toggle="collapse" data-bs-target="#duzenleMacPaneli"></button>
            </div>
            <form method="POST" class="row g-3 align-items-end">
                <input type="hidden" name="islem" value="mac_guncelle">
                <input type="hidden" name="kayit_id" id="edit_mac_id">
                <?php foreach ($macSutunlar as $sutun):
                    if ($sutun['column_name'] === $macPk) continue;
                    macFormAlaniCiz($sutun, $evKolonu, $depKolonu, $stadKolonu, $hakemKolonu, $macChecks, $takimlar, $stadyumHaritasi, $hakemHaritasi, 'edit_mac_');
                endforeach; ?>
                <div class="col-md-3 text-md-end">
                    <button type="submit" class="btn btn-primary w-100">
                        <i class="bi bi-check2-all me-1"></i> Skoru &amp; Bilgileri Kaydet
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- BENTO ÖZET KARTLARI -->
    <div class="row g-3 mb-4">
        <div class="col-md-4">
            <div class="bento-stat">
                <div>
                    <div class="bento-stat-label">Toplam Karşılaşma</div>
                    <div class="bento-stat-value"><?= count($maclar) ?></div>
                </div>
                <div class="bento-icon-box bento-icon-sage">
                    <i class="bi bi-calendar2-week-fill"></i>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="bento-stat">
                <div>
                    <div class="bento-stat-label">Tamamlanan / Bekleyen</div>
                    <div class="bento-stat-value" style="font-size: 1.3rem;">
                        <?= $tamamlananSayisi ?> <span class="fs-6 fw-normal text-muted">Oynandı •</span> <?= count($maclar) - $tamamlananSayisi ?> <span class="fs-6 fw-normal text-muted">Bekliyor</span>
                    </div>
                </div>
                <div class="bento-icon-box bento-icon-blush">
                    <i class="bi bi-stopwatch-fill"></i>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="bento-stat">
                <div>
                    <div class="bento-stat-label">Ligde Atılan Toplam Gol</div>
                    <div class="bento-stat-value"><?= $toplamGol ?></div>
                </div>
                <div class="bento-icon-box bento-icon-sage">
                    <i class="bi bi-trophy-fill"></i>
                </div>
            </div>
        </div>
    </div>

    <!-- FİKSTÜR LİSTESİ VE CANLI ARAMA -->
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3 mt-4">
        <div class="d-flex align-items-center gap-2">
            <h5 class="fw-bold mb-0" style="font-family: 'Outfit', sans-serif; font-size: 1.35rem;">
                <i class="bi bi-list-ul me-2 text-primary"></i>Tüm Fikstür
            </h5>
            <span id="macCanliSayac" class="badge bg-primary"><?= count($maclar) ?> Kayıt</span>
        </div>

        <div class="input-group input-group-sm" style="max-width: 320px;">
            <span class="input-group-text bg-white"><i class="bi bi-search text-muted"></i></span>
            <input type="text"
                   class="form-control"
                   placeholder="Takım, stadyum veya tarih ara..."
                   data-live-search
                   data-target="#macListesiAlani"
                   data-count-target="#macCanliSayac">
        </div>
    </div>

    <div id="macListesiAlani" class="row g-3">
        <?php if (empty($maclar)): ?>
            <div class="col-12">
                <div class="card p-4 text-center text-muted small">
                    Henüz fikstürde karşılaşma bulunmuyor.
                </div>
            </div>
        <?php else: ?>
            <?php foreach ($maclar as $m):
                $mId = (int)$m[$macPk];
                $evAd = $m['ev_adi'] ?? 'Ev Sahibi';
                $depAd = $m['dep_adi'] ?? 'Deplasman';
                $evGol = ($evGolKolonu && $m[$evGolKolonu] !== null) ? (int)$m[$evGolKolonu] : null;
                $depGol = ($depGolKolonu && $m[$depGolKolonu] !== null) ? (int)$m[$depGolKolonu] : null;
                $skorMetni = ($evGol !== null && $depGol !== null) ? ($evGol . ' - ' . $depGol) : 'VS';
                $tarihBilgi = !empty($m[$tarihKolonu]) ? (string)$m[$tarihKolonu] : 'Tarih Belirtilmedi';
                $stadAd = ($stadKolonu && !empty($m[$stadKolonu]) && isset($stadyumHaritasi[(int)$m[$stadKolonu]]))
                    ? $stadyumHaritasi[(int)$m[$stadKolonu]]
                    : null;
                $hakemAd = ($hakemKolonu && !empty($m[$hakemKolonu]) && isset($hakemHaritasi[(int)$m[$hakemKolonu]]))
                    ? $hakemHaritasi[(int)$m[$hakemKolonu]]
                    : 'Hakem Atanmadı';
            ?>
                <div class="col-md-6" data-search-item>
                    <div class="match-card d-flex flex-column justify-content-between h-100">
                        <div class="d-flex justify-content-between align-items-center text-muted mb-3" style="font-size: 0.75rem;">
                            <span>
                                <i class="bi bi-calendar3 me-1"></i><?= h($tarihBilgi) ?>
                                <?php if ($stadAd): ?> • <i class="bi bi-geo-alt me-1"></i><?= h($stadAd) ?><?php endif; ?>
                            </span>
                            <span><i class="bi bi-person-badge me-1"></i><?= h($hakemAd) ?></span>
                        </div>

                        <div class="d-flex align-items-center justify-content-between my-2">
                            <div class="d-flex align-items-center gap-2" style="width: 38%;">
                                <span class="team-monogram m-0"><?= h(takimKisaltma($evAd)) ?></span>
                                <span class="fw-bold small"><?= h($evAd) ?></span>
                            </div>

                            <div class="text-center">
                                <span class="score-pill"><?= h($skorMetni) ?></span>
                            </div>

                            <div class="d-flex align-items-center justify-content-end gap-2 text-end" style="width: 38%;">
                                <span class="fw-bold small"><?= h($depAd) ?></span>
                                <span class="team-monogram m-0 away"><?= h(takimKisaltma($depAd)) ?></span>
                            </div>
                        </div>

                        <div class="d-flex justify-content-end gap-1 pt-3 mt-2 border-top" style="border-color: #edf2ef !important;">
                            <button type="button"
                                    class="btn btn-soft btn-sm"
                                    onclick='StudioEditor.ac("duzenleMacPaneli", <?= json_encode($m, JSON_UNESCAPED_UNICODE) ?>, "edit_mac_", "edit_mac_id", <?= $mId ?>)'>
                                <i class="bi bi-pencil-square me-1"></i>Skor / Tarih Güncelle
                            </button>
                            <form method="POST" class="d-inline" onsubmit="return confirm('Bu karşılaşmayı silmek istediğine emin misin?');">
                                <input type="hidden" name="islem" value="mac_sil">
                                <input type="hidden" name="kayit_id" value="<?= $mId ?>">
                                <button type="submit" class="btn btn-outline-danger btn-sm"><i class="bi bi-trash3"></i></button>
                            </form>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>

</div>

<footer class="designer-footer">
    Sima Nur Güler • Veritabanı Yönetim Sistemleri Projesi
</footer>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="app.js"></script>
</body>
</html>