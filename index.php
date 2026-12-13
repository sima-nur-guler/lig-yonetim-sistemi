<?php
require_once 'db.php';

$sezonlar = $pdo->query('SELECT * FROM "Sezonlar" ORDER BY sezon_no DESC')->fetchAll(PDO::FETCH_ASSOC);
$seciliSezon = isset($_GET['sezon_no']) ? (int)$_GET['sezon_no'] : (int)($sezonlar[0]['sezon_no'] ?? 1);

$seciliSezonAdi = '';
$seciliLigNo = null;
foreach ($sezonlar as $s) {
    if ((int)$s['sezon_no'] === $seciliSezon) {
        $seciliSezonAdi = $s['sezon_adi'] ?? '';
        $seciliLigNo = $s['lig_no'] ?? null;
        break;
    }
}

// 1. Veritabanı fonksiyonundan oynanan maçlara ait puan durumunu çek
$stmt = $pdo->prepare('SELECT * FROM sezon_puan_durumu_getir(:sezon_no)');
$stmt->execute([':sezon_no' => $seciliSezon]);
$hamPuanDurumu = $stmt->fetchAll(PDO::FETCH_ASSOC);

$mevcutById = [];
$mevcutByAd = [];
foreach ($hamPuanDurumu as $satir) {
    $ad = trim((string)($satir['takim_adi'] ?? $satir['adi'] ?? ''));
    if (isset($satir['takim_no'])) {
        $mevcutById[(int)$satir['takim_no']] = $satir;
    }
    if ($ad !== '') {
        $mevcutByAd[mb_strtolower($ad, 'UTF-8')] = $satir;
    }
}

function takimAktifMi(array $takim): bool {
    foreach (['aktif_mi', 'aktif'] as $boolKol) {
        if (array_key_exists($boolKol, $takim) && $takim[$boolKol] !== null) {
            $val = $takim[$boolKol];
            if ($val === false || $val === 'f' || $val === 'false' || $val === 0 || $val === '0') {
                return false;
            }
        }
    }
    foreach (['durum', 'statu'] as $durumKol) {
        if (array_key_exists($durumKol, $takim) && $takim[$durumKol] !== null) {
            $str = mb_strtolower(trim((string)$takim[$durumKol]), 'UTF-8');
            if (in_array($str, ['pasif', 'kapalı', 'kapali', 'kapanan', 'inactive', '0', 'false'], true)) {
                return false;
            }
        }
    }
    return true;
}

// 2. Takimlar tablosundaki yalnızca AKTİF kulüpleri çek ve maç yapmayanları 0 puanla tabloya ekle
$tumTakimlar = $pdo->query('SELECT * FROM "Takimlar" ORDER BY adi ASC')->fetchAll(PDO::FETCH_ASSOC);
$puanDurumu = [];

foreach ($tumTakimlar as $takim) {
    // Pasif / kapanan kulüpleri puan tablosuna alma
    if (!takimAktifMi($takim)) {
        continue;
    }

    // Eğer hem Sezonlar hem Takimlar tablosunda lig_no tanımlıysa sadece ilgili ligin takımlarını al
    if ($seciliLigNo !== null && isset($takim['lig_no']) && $takim['lig_no'] !== null && (int)$takim['lig_no'] !== (int)$seciliLigNo) {
        continue;
    }

    $tId = (int)$takim['takim_no'];
    $tAd = trim((string)($takim['adi'] ?? 'Takım #' . $tId));
    $adAnahtar = mb_strtolower($tAd, 'UTF-8');

    $kayit = $mevcutById[$tId] ?? $mevcutByAd[$adAnahtar] ?? null;

    if ($kayit !== null) {
        $om   = (int)($kayit['oynanan_mac'] ?? $kayit['om'] ?? 0);
        $g    = (int)($kayit['galibiyet'] ?? $kayit['g'] ?? 0);
        $b    = (int)($kayit['beraberlik'] ?? $kayit['b'] ?? 0);
        $m    = (int)($kayit['maglubiyet'] ?? $kayit['m'] ?? 0);
        $ag   = (int)($kayit['atilan_gol'] ?? $kayit['ag'] ?? 0);
        $yg   = (int)($kayit['yenilen_gol'] ?? $kayit['yg'] ?? 0);
        $av   = (int)($kayit['averaj'] ?? $kayit['av'] ?? ($ag - $yg));
        $puan = (int)($kayit['puan'] ?? $kayit['p'] ?? 0);
    } else {
        $om = $g = $b = $m = $ag = $yg = $av = $puan = 0;
    }

    $puanDurumu[] = [
        'takim_no'    => $tId,
        'takim_adi'   => $tAd,
        'oynanan_mac' => $om,
        'galibiyet'   => $g,
        'beraberlik'  => $b,
        'maglubiyet'  => $m,
        'atilan_gol'  => $ag,
        'yenilen_gol' => $yg,
        'averaj'      => $av,
        'puan'        => $puan
    ];
}

// Puan > Averaj > Atılan Gol > Takım Adı sırasına göre sırala
usort($puanDurumu, function (array $x, array $y): int {
    return ($y['puan'] <=> $x['puan'])
        ?: ($y['averaj'] <=> $x['averaj'])
        ?: ($y['atilan_gol'] <=> $x['atilan_gol'])
        ?: strcmp($x['takim_adi'], $y['takim_adi']);
});

$toplamGol = 0;
$toplamOynanan = 0;
foreach ($puanDurumu as $satir) {
    $toplamGol += $satir['atilan_gol'];
    $toplamOynanan += $satir['oynanan_mac'];
}

$liderTakim = ($toplamOynanan > 0 && !empty($puanDurumu)) ? $puanDurumu[0]['takim_adi'] : 'Henüz Başlamadı';
$liderPuan  = ($toplamOynanan > 0 && !empty($puanDurumu)) ? $puanDurumu[0]['puan'] : 0;

function takimKisaltmaPuan(string $ad): string {
    $temiz = mb_strtoupper(trim($ad), 'UTF-8');
    if (str_starts_with($temiz, 'BEŞ')) return 'BJK';
    if (str_starts_with($temiz, 'FEN')) return 'FB';
    if (str_starts_with($temiz, 'GAL')) return 'GS';
    return mb_substr($temiz, 0, 3, 'UTF-8');
}
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Puan Durumu - Lig Stüdyosu</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link rel="stylesheet" href="style.css">
</head>
<body>

<?php include 'navbar.php'; ?>

<div class="studio-container pb-5">

    <!-- STADYUM ÇİZGİLİ MAÇ GÜNÜ BAŞLIĞI -->
    <div class="editorial-header">
        <div>
            <div class="editorial-eyebrow"><i class="bi bi-broadcast me-1"></i> <?= htmlspecialchars($seciliSezonAdi ?: 'Aktif Sezon') ?> • Canlı Lig Tablosu</div>
            <h1 class="editorial-title">Puan Durumu</h1>
            <p class="editorial-subtitle">Maç sonuçlarıyla tetiklenen anlık sıralama, averaj ve galibiyet istatistikleri.</p>
        </div>

        <form method="GET" class="d-flex align-items-center gap-2">
            <label for="sezonSec" class="form-label mb-0 text-nowrap">Sezon:</label>
            <select name="sezon_no" id="sezonSec" class="form-select" style="min-width: 155px;" onchange="this.form.submit()">
                <?php foreach ($sezonlar as $sez): ?>
                    <option value="<?= $sez['sezon_no'] ?>" <?= (int)$sez['sezon_no'] === $seciliSezon ? 'selected' : '' ?>>
                        <?= htmlspecialchars($sez['sezon_adi']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </form>
    </div>

    <!-- BENTO ÖZET KARTLARI -->
    <div class="row g-3 mb-4">
        <div class="col-md-4">
            <div class="bento-stat">
                <div>
                    <div class="bento-stat-label">Zirvedeki Kulüp</div>
                    <div class="bento-stat-value" style="font-size: 1.65rem;"><?= htmlspecialchars($liderTakim) ?></div>
                </div>
                <div class="bento-icon-box bento-icon-blush">
                    <i class="bi bi-trophy-fill"></i>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="bento-stat">
                <div>
                    <div class="bento-stat-label">Liderlik Puanı</div>
                    <div class="bento-stat-value"><?= $liderPuan ?> <span class="fs-6 fw-normal text-muted">PT</span></div>
                </div>
                <div class="bento-icon-box bento-icon-sage">
                    <i class="bi bi-graph-up-arrow"></i>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="bento-stat">
                <div>
                    <div class="bento-stat-label">Sezon Gol Sayısı</div>
                    <div class="bento-stat-value"><?= $toplamGol ?></div>
                </div>
                <div class="bento-icon-box bento-icon-sage">
                    <i class="bi bi-dribbble"></i>
                </div>
            </div>
        </div>
    </div>

    <!-- PUAN TABLOSU -->
    <div class="card">
        <div class="card-header d-flex justify-content-between align-items-center">
            <span class="fw-bold"><i class="bi bi-shield-check me-2 text-primary"></i>Lig Sıralaması</span>
            <span class="badge bg-primary"><?= count($puanDurumu) ?> Kulüp</span>
        </div>
        <div class="card-body p-0">
            <?php if (empty($puanDurumu)): ?>
                <div class="p-4">
                    <div class="alert alert-info mb-0 d-flex align-items-center justify-content-between flex-wrap gap-2">
                        <span><i class="bi bi-dribbble me-2"></i>Sistemde aktif kulüp bulunmuyor.</span>
                        <a href="takim_oyuncu.php" class="btn btn-primary btn-sm">Takımlar &amp; Kadro'ya Git</a>
                    </div>
                </div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-hover align-middle">
                        <thead class="table-dark">
                            <tr>
                                <th class="text-center" style="width: 65px;">#</th>
                                <th>Kulüp</th>
                                <th class="text-center">OM</th>
                                <th class="text-center">G</th>
                                <th class="text-center">B</th>
                                <th class="text-center">M</th>
                                <th class="text-center">AG</th>
                                <th class="text-center">YG</th>
                                <th class="text-center">AV</th>
                                <th class="text-center">Puan</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($puanDurumu as $index => $satir):
                                $takimAdi = $satir['takim_adi'];
                                $om   = $satir['oynanan_mac'];
                                $g    = $satir['galibiyet'];
                                $b    = $satir['beraberlik'];
                                $m    = $satir['maglubiyet'];
                                $ag   = $satir['atilan_gol'];
                                $yg   = $satir['yenilen_gol'];
                                $av   = $satir['averaj'];
                                $puan = $satir['puan'];
                                $gercekLiderMi = ($index === 0 && $om > 0);
                            ?>
                                <tr class="<?= $gercekLiderMi ? 'leader-row' : '' ?>">
                                    <td class="text-center">
                                        <?php if ($gercekLiderMi): ?>
                                            <span class="badge bg-success">1</span>
                                        <?php else: ?>
                                            <span class="text-muted fw-bold"><?= $index + 1 ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div class="d-flex align-items-center gap-3">
                                            <div class="team-monogram m-0 <?= $index % 2 === 1 ? 'away' : '' ?>" style="width: 38px; height: 38px; font-size: 0.82rem;">
                                                <?= htmlspecialchars(takimKisaltmaPuan($takimAdi)) ?>
                                            </div>
                                            <div>
                                                <div class="fw-bold"><?= htmlspecialchars($takimAdi) ?></div>
                                                <?php if ($gercekLiderMi): ?>
                                                    <span class="text-muted" style="font-size: 0.72rem;"><i class="bi bi-star-fill text-warning me-1"></i>Liderlik Koltuğu</span>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                    </td>
                                    <td class="text-center fw-semibold"><?= $om ?></td>
                                    <td class="text-center"><span class="form-pill form-w"><?= $g ?></span></td>
                                    <td class="text-center"><span class="form-pill form-d"><?= $b ?></span></td>
                                    <td class="text-center"><span class="form-pill form-l"><?= $m ?></span></td>
                                    <td class="text-center"><?= $ag ?></td>
                                    <td class="text-center"><?= $yg ?></td>
                                    <td class="text-center fw-semibold"><?= $av > 0 ? "+$av" : $av ?></td>
                                    <td class="text-center">
                                        <span class="score-pill" style="padding: 0.3rem 0.9rem; font-size: 0.9rem;"><?= $puan ?></span>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>

</div>

<footer class="designer-footer">
    Sima Nur Güler • Veritabanı Yönetim Sistemleri Projesi
</footer>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>