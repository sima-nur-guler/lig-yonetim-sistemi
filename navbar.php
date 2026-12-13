<?php
$aktifSayfa = basename($_SERVER['PHP_SELF'] ?? 'index.php');
$yonetimSayfalari = ['hakem_stadyum.php', 'lig_antrenor.php'];
$yonetimAktifMi = in_array($aktifSayfa, $yonetimSayfalari, true);

function navLinkSinifi(bool $aktif): string {
    $temel = 'nav-link rounded-pill px-3 py-2 text-nowrap';
    return $aktif ? $temel . ' active fw-semibold text-white' : $temel . ' text-dark fw-medium';
}

function navLinkStili(bool $aktif): string {
    return $aktif
        ? 'background-color: #132a1e; font-size: 0.87rem;'
        : 'font-size: 0.87rem;';
}
?>
<div class="studio-container pt-3 pb-2">
    <nav class="navbar navbar-expand-lg bg-white shadow-sm px-3 py-2" style="border-radius: 999px; border: 1px solid rgba(19, 42, 30, 0.08);">
        <div class="container-fluid px-1">
            <a class="navbar-brand fw-bold d-flex align-items-center gap-2 m-0" href="index.php" style="font-family: 'Outfit', sans-serif; color: #132a1e; letter-spacing: -0.02em;">
                <span class="d-inline-block rounded-circle" style="width: 11px; height: 11px; background-color: #40916c; box-shadow: 0 0 0 4px rgba(64, 145, 108, 0.18);"></span>
                <span>Lig Stüdyosu</span>
            </a>

            <button class="navbar-toggler border-0" type="button" data-bs-toggle="collapse" data-bs-target="#studioPillNavbar">
                <span class="navbar-toggler-icon"></span>
            </button>

            <div class="collapse navbar-collapse justify-content-end" id="studioPillNavbar">
                <ul class="navbar-nav align-items-lg-center gap-1 mt-2 mt-lg-0">
                    <li class="nav-item">
                        <a class="<?= navLinkSinifi($aktifSayfa === 'index.php') ?>" style="<?= navLinkStili($aktifSayfa === 'index.php') ?>" href="index.php">
                            Puan Durumu
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="<?= navLinkSinifi($aktifSayfa === 'takim_oyuncu.php') ?>" style="<?= navLinkStili($aktifSayfa === 'takim_oyuncu.php') ?>" href="takim_oyuncu.php">
                            Takımlar &amp; Kadro
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="<?= navLinkSinifi($aktifSayfa === 'maclar.php') ?>" style="<?= navLinkStili($aktifSayfa === 'maclar.php') ?>" href="maclar.php">
                            Fikstür &amp; Skor
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="<?= navLinkSinifi($aktifSayfa === 'istatistik_ceza.php') ?>" style="<?= navLinkStili($aktifSayfa === 'istatistik_ceza.php') ?>" href="istatistik_ceza.php">
                            İstatistik &amp; Ceza
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="<?= navLinkSinifi($aktifSayfa === 'transfer.php') ?>" style="<?= navLinkStili($aktifSayfa === 'transfer.php') ?>" href="transfer.php">
                            Transfer
                        </a>
                    </li>
                    <li class="nav-item dropdown">
                        <a class="<?= navLinkSinifi($yonetimAktifMi) ?> dropdown-toggle"
                           style="<?= navLinkStili($yonetimAktifMi) ?>"
                           href="#"
                           role="button"
                           data-bs-toggle="dropdown"
                           aria-expanded="false">
                            Yönetim
                        </a>
                        <ul class="dropdown-menu dropdown-menu-end border-0 shadow-lg p-2 mt-2" style="border-radius: 16px; min-width: 220px;">
                            <li>
                                <a class="dropdown-item rounded-3 py-2 d-flex align-items-center gap-2 <?= $aktifSayfa === 'hakem_stadyum.php' ? 'active fw-semibold' : '' ?>"
                                   style="<?= $aktifSayfa === 'hakem_stadyum.php' ? 'background-color: #132a1e;' : '' ?>"
                                   href="hakem_stadyum.php">
                                    <i class="bi bi-person-badge"></i>
                                    <span>Hakem, Stadyum &amp; Atama</span>
                                </a>
                            </li>
                            <li>
                                <a class="dropdown-item rounded-3 py-2 d-flex align-items-center gap-2 <?= $aktifSayfa === 'lig_antrenor.php' ? 'active fw-semibold' : '' ?>"
                                   style="<?= $aktifSayfa === 'lig_antrenor.php' ? 'background-color: #132a1e;' : '' ?>"
                                   href="lig_antrenor.php">
                                    <i class="bi bi-diagram-3"></i>
                                    <span>Lig, Sezon &amp; Antrenör</span>
                                </a>
                            </li>
                        </ul>
                    </li>
                </ul>
            </div>
        </div>
    </nav>
</div>