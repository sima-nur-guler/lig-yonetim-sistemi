<?php
require_once 'db.php';

$mesaj = null;
$mesajTipi = 'success';
$aktifDrawer = null;
$aktifTab = $_POST['aktif_tab'] ?? ($_GET['tab'] ?? 'atama');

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
        'stadyum_adi' => 'Stadyum Adı',
        'adi' => 'Adı',
        'ad' => 'Adı',
        'soyadi' => 'Soyadı',
        'soyad' => 'Soyadı',
        'sehir' => 'Şehir',
        'kapasite' => 'Kapasite',
        'zemin_turu' => 'Zemin',
        'zemin' => 'Zemin',
        'acilis_yili' => 'Açılış Yılı',
        'adres' => 'Konum / Adres',
        'klasman' => 'Klasman',
        'kokart' => 'Kokart',
        'lisans_no' => 'Lisans No',
        'deneyim_yili' => 'Deneyim (Yıl)',
        'dogum_tarihi' => 'Doğum Tarihi',
        'aktif_mi' => 'Durum',
        'gorev' => 'Görev',
        'rol' => 'Rol'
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
$stadyumTablo = in_array('Stadyumlar', $tumTablolar, true) ? 'Stadyumlar' : null;
$hakemTablo   = in_array('Hakemler', $tumTablolar, true) ? 'Hakemler' : null;
$atamaTablo   = in_array('Mac_Hakemleri', $tumTablolar, true) ? 'Mac_Hakemleri' : null;

$stadMeta  = tabloMetaHazirla($pdo, $stadyumTablo);
$hakemMeta = tabloMetaHazirla($pdo, $hakemTablo);
$atamaMeta = tabloMetaHazirla($pdo, $atamaTablo);
$macMeta   = tabloMetaHazirla($pdo, 'Maclar');

$stadAdKolonu = $stadMeta
    ? (in_array('stadyum_adi', $stadMeta['sutun_adlari'], true) ? 'stadyum_adi' : (in_array('adi', $stadMeta['sutun_adlari'], true) ? 'adi' : ($stadMeta['sutun_adlari'][1] ?? 'stadyum_adi')))
    : 'stadyum_adi';

$hakemAdKolonu = $hakemMeta
    ? (in_array('adi', $hakemMeta['sutun_adlari'], true) ? 'adi' : (in_array('ad', $hakemMeta['sutun_adlari'], true) ? 'ad' : null))
    : null;
$hakemSoyadKolonu = $hakemMeta
    ? (in_array('soyadi', $hakemMeta['sutun_adlari'], true) ? 'soyadi' : (in_array('soyad', $hakemMeta['sutun_adlari'], true) ? 'soyad' : null))
    : null;
$hakemKlasmanKolonu = $hakemMeta
    ? (in_array('klasman', $hakemMeta['sutun_adlari'], true) ? 'klasman' : (in_array('kokart', $hakemMeta['sutun_adlari'], true) ? 'kokart' : null))
    : null;

$macHakemKolonu = null;
$macStadyumKolonu = null;
$macTakimKolonlari = [];
if ($macMeta) {
    foreach ($macMeta['fks'] as $kol => $info) {
        if ($hakemMeta && $info['tablo'] === $hakemMeta['tablo']) $macHakemKolonu = $kol;
        elseif ($stadMeta && $info['tablo'] === $stadMeta['tablo']) $macStadyumKolonu = $kol;
        elseif ($info['tablo'] === 'Takimlar') $macTakimKolonlari[] = $kol;
    }
}
$evTakimKolonu  = $macTakimKolonlari[0] ?? 'ev_sahibi_takim_no';
$depTakimKolonu = $macTakimKolonlari[1] ?? 'deplasman_takim_no';
$macTarihKolonu = ($macMeta && in_array('tarih', $macMeta['sutun_adlari'], true)) ? 'tarih' : 'mac_tarihi';

$atamaMacKolonu   = 'mac_no';
$atamaHakemKolonu = 'hakem_no';
$atamaGorevKolonu = null;
$gorevSecenekleri  = ['Orta Hakem', '1. Yardımcı Hakem', '2. Yardımcı Hakem', '4. Hakem', 'VAR'];

if ($atamaMeta) {
    foreach ($atamaMeta['fks'] as $kol => $info) {
        if ($info['tablo'] === 'Maclar') $atamaMacKolonu = $kol;
        if ($hakemMeta && $info['tablo'] === $hakemMeta['tablo']) $atamaHakemKolonu = $kol;
    }
    foreach ($atamaMeta['sutun_adlari'] as $col) {
        if (preg_match('/(gorev|rol|tip|tur)/i', $col)) {
            $atamaGorevKolonu = $col;
            if (!empty($atamaMeta['checks'][$col])) {
                $gorevSecenekleri = $atamaMeta['checks'][$col];
            }
            break;
        }
    }
}

// POST İŞLEMLERİ
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $islem = $_POST['islem'] ?? '';

    try {
        if ($islem === 'stadyum_ekle' && $stadMeta) {
            $aktifTab = 'stadyumlar';
            $aktifDrawer = 'yeniStadyumPaneli';
            $kolonlar = [];
            $paramlar = [];
            $degerler = [];

            foreach ($stadMeta['sutunlar'] as $sutun) {
                $col = $sutun['column_name'];
                $bosOlabilir = ($sutun['is_nullable'] === 'YES');

                if ($col === $stadMeta['pk']) {
                    if (!otomatikDegerUretiyorMu($sutun)) {
                        $yeniId = (int)$pdo->query('SELECT COALESCE(MAX("' . $col . '"), 0) + 1 FROM "' . $stadMeta['tablo'] . '"')->fetchColumn();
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

            $sql = 'INSERT INTO "' . $stadMeta['tablo'] . '" (' . implode(', ', $kolonlar) . ') VALUES (' . implode(', ', $paramlar) . ')';
            $stmt = $pdo->prepare($sql);
            foreach ($degerler as $k => [$v, $t]) {
                $stmt->bindValue($k, $v, $t);
            }
            $stmt->execute();

            $aktifDrawer = null;
            $mesaj = "Yeni stadyum sisteme kaydedildi.";
        } elseif ($islem === 'stadyum_guncelle' && $stadMeta) {
            $aktifTab = 'stadyumlar';
            $pkDeger = (int)$_POST['kayit_id'];
            $setParcalar = [];
            $degerler = [':pk_id' => [$pkDeger, PDO::PARAM_INT]];

            foreach ($stadMeta['sutunlar'] as $sutun) {
                $col = $sutun['column_name'];
                if ($col === $stadMeta['pk']) continue;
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
                $sql = 'UPDATE "' . $stadMeta['tablo'] . '" SET ' . implode(', ', $setParcalar) . ' WHERE "' . $stadMeta['pk'] . '" = :pk_id';
                $stmt = $pdo->prepare($sql);
                foreach ($degerler as $k => [$v, $t]) {
                    $stmt->bindValue($k, $v, $t);
                }
                $stmt->execute();
                $mesaj = "Stadyum bilgileri güncellendi.";
            }
        } elseif ($islem === 'stadyum_sil' && $stadMeta) {
            $aktifTab = 'stadyumlar';
            $stmt = $pdo->prepare('DELETE FROM "' . $stadMeta['tablo'] . '" WHERE "' . $stadMeta['pk'] . '" = :id');
            $stmt->execute([':id' => (int)$_POST['kayit_id']]);
            $mesaj = "Stadyum kaydı silindi.";
        } elseif ($islem === 'hakem_ekle' && $hakemMeta) {
            $aktifTab = 'hakemler';
            $aktifDrawer = 'yeniHakemPaneli';
            $kolonlar = [];
            $paramlar = [];
            $degerler = [];

            foreach ($hakemMeta['sutunlar'] as $sutun) {
                $col = $sutun['column_name'];
                $bosOlabilir = ($sutun['is_nullable'] === 'YES');

                if ($col === $hakemMeta['pk']) {
                    if (!otomatikDegerUretiyorMu($sutun)) {
                        $yeniId = (int)$pdo->query('SELECT COALESCE(MAX("' . $col . '"), 0) + 1 FROM "' . $hakemMeta['tablo'] . '"')->fetchColumn();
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

            $sql = 'INSERT INTO "' . $hakemMeta['tablo'] . '" (' . implode(', ', $kolonlar) . ') VALUES (' . implode(', ', $paramlar) . ')';
            $stmt = $pdo->prepare($sql);
            foreach ($degerler as $k => [$v, $t]) {
                $stmt->bindValue($k, $v, $t);
            }
            $stmt->execute();

            $aktifDrawer = null;
            $mesaj = "Yeni hakem kadroya eklendi.";
        } elseif ($islem === 'hakem_guncelle' && $hakemMeta) {
            $aktifTab = 'hakemler';
            $pkDeger = (int)$_POST['kayit_id'];
            $setParcalar = [];
            $degerler = [':pk_id' => [$pkDeger, PDO::PARAM_INT]];

            foreach ($hakemMeta['sutunlar'] as $sutun) {
                $col = $sutun['column_name'];
                if ($col === $hakemMeta['pk']) continue;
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
                $sql = 'UPDATE "' . $hakemMeta['tablo'] . '" SET ' . implode(', ', $setParcalar) . ' WHERE "' . $hakemMeta['pk'] . '" = :pk_id';
                $stmt = $pdo->prepare($sql);
                foreach ($degerler as $k => [$v, $t]) {
                    $stmt->bindValue($k, $v, $t);
                }
                $stmt->execute();
                $mesaj = "Hakem bilgileri güncellendi.";
            }
        } elseif ($islem === 'hakem_sil' && $hakemMeta) {
            $aktifTab = 'hakemler';
            $stmt = $pdo->prepare('DELETE FROM "' . $hakemMeta['tablo'] . '" WHERE "' . $hakemMeta['pk'] . '" = :id');
            $stmt->execute([':id' => (int)$_POST['kayit_id']]);
            $mesaj = "Hakem kaydı silindi.";
        } elseif ($islem === 'hakem_ata' && $macMeta && $hakemMeta) {
            $aktifTab = 'atama';
            $macId = (int)$_POST['mac_no'];
            $hakemId = (int)($_POST['hakem_no'] ?? 0);
            $gorev = trim((string)($_POST['gorev'] ?? 'Orta Hakem'));

            if ($hakemId <= 0) {
                throw new RuntimeException("Lütfen atanacak hakemi seçin.");
            }

            $pdo->beginTransaction();

            if ($macHakemKolonu !== null && ($gorev === 'Orta Hakem' || $atamaMeta === null)) {
                $stmt = $pdo->prepare('UPDATE "Maclar" SET "' . $macHakemKolonu . '" = :hakem_id WHERE "' . $macMeta['pk'] . '" = :mac_id');
                $stmt->execute([':hakem_id' => $hakemId, ':mac_id' => $macId]);
            }

            if ($atamaMeta !== null) {
                $kontrolStmt = $pdo->prepare('SELECT 1 FROM "' . $atamaMeta['tablo'] . '" WHERE "' . $atamaMacKolonu . '" = :m AND "' . $atamaHakemKolonu . '" = :h');
                $kontrolStmt->execute([':m' => $macId, ':h' => $hakemId]);
                $zatenAtanmis = (bool)$kontrolStmt->fetchColumn();

                if ($zatenAtanmis) {
                    if ($atamaGorevKolonu !== null) {
                        $upd = $pdo->prepare('UPDATE "' . $atamaMeta['tablo'] . '" SET "' . $atamaGorevKolonu . '" = :gorev WHERE "' . $atamaMacKolonu . '" = :m AND "' . $atamaHakemKolonu . '" = :h');
                        $upd->execute([':gorev' => $gorev, ':m' => $macId, ':h' => $hakemId]);
                    }
                } else {
                    $cols = ['"' . $atamaMacKolonu . '"', '"' . $atamaHakemKolonu . '"'];
                    $vals = [':mac_id', ':hakem_id'];
                    $params = [':mac_id' => $macId, ':hakem_id' => $hakemId];

                    foreach ($atamaMeta['sutunlar'] as $sutun) {
                        $c = $sutun['column_name'];
                        if ($c === $atamaMeta['pk'] && $c !== $atamaMacKolonu && $c !== $atamaHakemKolonu && !otomatikDegerUretiyorMu($sutun)) {
                            $yeniId = (int)$pdo->query('SELECT COALESCE(MAX("' . $c . '"), 0) + 1 FROM "' . $atamaMeta['tablo'] . '"')->fetchColumn();
                            $cols[] = '"' . $c . '"';
                            $vals[] = ':pk_id';
                            $params[':pk_id'] = $yeniId;
                        }
                    }

                    if ($atamaGorevKolonu !== null) {
                        $cols[] = '"' . $atamaGorevKolonu . '"';
                        $vals[] = ':gorev';
                        $params[':gorev'] = $gorev;
                    }

                    $ins = $pdo->prepare('INSERT INTO "' . $atamaMeta['tablo'] . '" (' . implode(', ', $cols) . ') VALUES (' . implode(', ', $vals) . ')');
                    $ins->execute($params);
                }
            }

            $pdo->commit();
            $mesaj = "Hakem ataması karşılaşmaya kaydedildi.";
        } elseif ($islem === 'hakem_atama_sil' && $macMeta) {
            $aktifTab = 'atama';
            $macId = (int)$_POST['mac_no'];
            $hakemId = (int)$_POST['hakem_no'];

            $pdo->beginTransaction();

            if ($atamaMeta !== null) {
                $del = $pdo->prepare('DELETE FROM "' . $atamaMeta['tablo'] . '" WHERE "' . $atamaMacKolonu . '" = :m AND "' . $atamaHakemKolonu . '" = :h');
                $del->execute([':m' => $macId, ':h' => $hakemId]);
            }

            if ($macHakemKolonu !== null) {
                $upd = $pdo->prepare('UPDATE "Maclar" SET "' . $macHakemKolonu . '" = NULL WHERE "' . $macMeta['pk'] . '" = :m AND "' . $macHakemKolonu . '" = :h');
                $upd->execute([':m' => $macId, ':h' => $hakemId]);
            }

            $pdo->commit();
            $mesaj = "Hakem görevlendirmesi maçtan kaldırıldı.";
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

// VERİLERİ ÇEKME
$stadyumlar = $stadMeta
    ? $pdo->query('SELECT * FROM "' . $stadMeta['tablo'] . '" ORDER BY "' . $stadAdKolonu . '" ASC')->fetchAll(PDO::FETCH_ASSOC)
    : [];

$stadyumHaritasi = [];
if ($stadMeta) {
    foreach ($stadyumlar as $s) {
        $stadyumHaritasi[(int)$s[$stadMeta['pk']]] = $s[$stadAdKolonu] ?? ('Stadyum #' . $s[$stadMeta['pk']]);
    }
}

$stadyumKulupSayilari = [];
foreach ($pdo->query('SELECT stadyum_no, COUNT(*) AS sayi FROM "Takimlar" WHERE stadyum_no IS NOT NULL GROUP BY stadyum_no')->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $stadyumKulupSayilari[(int)$r['stadyum_no']] = (int)$r['sayi'];
}

$hakemler = [];
$hakemHaritasi = [];
if ($hakemMeta) {
    $orderCol = $hakemAdKolonu ? '"' . $hakemAdKolonu . '" ASC' : '"' . $hakemMeta['pk'] . '" ASC';
    $hakemler = $pdo->query('SELECT * FROM "' . $hakemMeta['tablo'] . '" ORDER BY ' . $orderCol)->fetchAll(PDO::FETCH_ASSOC);

    foreach ($hakemler as $hk) {
        $hId = (int)$hk[$hakemMeta['pk']];
        $isim = trim(($hakemAdKolonu ? ($hk[$hakemAdKolonu] ?? '') : '') . ' ' . ($hakemSoyadKolonu ? ($hk[$hakemSoyadKolonu] ?? '') : ''));
        if ($isim === '') $isim = 'Hakem #' . $hId;
        $klasman = ($hakemKlasmanKolonu && !empty($hk[$hakemKlasmanKolonu])) ? ' (' . $hk[$hakemKlasmanKolonu] . ')' : '';
        $hakemHaritasi[$hId] = [
            'tam_ad' => $isim,
            'etiket' => $isim . $klasman
        ];
    }
}

$maclar = [];
$hakemMacSayilari = [];
$atanmamisMacSayisi = 0;

if ($macMeta) {
    $orderMac = in_array($macTarihKolonu, $macMeta['sutun_adlari'], true)
        ? 'm."' . $macTarihKolonu . '" DESC, m."' . $macMeta['pk'] . '" DESC'
        : 'm."' . $macMeta['pk'] . '" DESC';

    $maclar = $pdo->query('
        SELECT m.*, t1.adi AS ev_adi, t2.adi AS dep_adi
        FROM "Maclar" m
        LEFT JOIN "Takimlar" t1 ON m."' . $evTakimKolonu . '" = t1.takim_no
        LEFT JOIN "Takimlar" t2 ON m."' . $depTakimKolonu . '" = t2.takim_no
        ORDER BY ' . $orderMac
    )->fetchAll(PDO::FETCH_ASSOC);

    $macAtamaListesi = [];
    if ($atamaMeta) {
        foreach ($pdo->query('SELECT * FROM "' . $atamaMeta['tablo'] . '"')->fetchAll(PDO::FETCH_ASSOC) as $at) {
            $mId = (int)$at[$atamaMacKolonu];
            $hId = (int)$at[$atamaHakemKolonu];
            $macAtamaListesi[$mId][$hId] = [
                'hakem_no' => $hId,
                'gorev' => $atamaGorevKolonu ? ($at[$atamaGorevKolonu] ?? 'Orta Hakem') : 'Orta Hakem'
            ];
        }
    }

    foreach ($maclar as &$m) {
        $mId = (int)$m[$macMeta['pk']];
        $liste = $macAtamaListesi[$mId] ?? [];

        if ($macHakemKolonu !== null && !empty($m[$macHakemKolonu])) {
            $directH = (int)$m[$macHakemKolonu];
            if (!isset($liste[$directH])) {
                $liste[$directH] = ['hakem_no' => $directH, 'gorev' => 'Orta Hakem'];
            }
        }

        $m['_atamalar'] = array_values($liste);
        if (empty($m['_atamalar'])) {
            $atanmamisMacSayisi++;
        } else {
            foreach ($m['_atamalar'] as $item) {
                $hId = $item['hakem_no'];
                $hakemMacSayilari[$hId] = ($hakemMacSayilari[$hId] ?? 0) + 1;
            }
        }
    }
    unset($m);
}

$macFiltre = $_GET['mac_filtre'] ?? 'tumu';
$gosterilecekMaclar = array_values(array_filter($maclar, function ($m) use ($macFiltre) {
    if ($macFiltre === 'atanmamis') return empty($m['_atamalar']);
    if ($macFiltre === 'atanmis') return !empty($m['_atamalar']);
    return true;
}));

function dinamikFormAlaniRender(array $sutun, array $meta, string $idOnEki = ''): void {
    $col = $sutun['column_name'];
    $tip = $sutun['data_type'];
    $zorunlu = ($sutun['is_nullable'] === 'NO' && !otomatikDegerUretiyorMu($sutun)) ? 'required' : '';
    $checkSecenekler = $meta['checks'][$col] ?? null;
    $inputId = $idOnEki !== '' ? ' id="' . h($idOnEki . $col) . '"' : '';
    ?>
    <div class="col-md-3">
        <label class="form-label"><?= h(sutunEtiketi($col)) ?></label>
        <?php if (!empty($checkSecenekler)): ?>
            <select name="<?= h($col) ?>"<?= $inputId ?> class="form-select" <?= $zorunlu ?>>
                <?php foreach ($checkSecenekler as $sec): ?>
                    <option value="<?= h($sec) ?>"><?= h($sec) ?></option>
                <?php endforeach; ?>
            </select>
        <?php elseif ($tip === 'boolean'): ?>
            <select name="<?= h($col) ?>"<?= $inputId ?> class="form-select">
                <option value="true">Evet / Aktif</option>
                <option value="false">Hayır / Pasif</option>
            </select>
        <?php elseif ($tip === 'date'): ?>
            <input type="date" name="<?= h($col) ?>"<?= $inputId ?> class="form-control" <?= $zorunlu ?>>
        <?php elseif (in_array($tip, ['integer', 'bigint', 'smallint'], true)): ?>
            <input type="number" name="<?= h($col) ?>"<?= $inputId ?> min="0" class="form-control" <?= $zorunlu ?>>
        <?php else: ?>
            <input type="text" name="<?= h($col) ?>"<?= $inputId ?> class="form-control" <?= $zorunlu ?>>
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
    <title>Hakem, Stadyum & Atama - Lig Stüdyosu</title>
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
            <div class="editorial-eyebrow mb-1"><i class="bi bi-person-badge-fill me-1"></i> MHK &amp; Saha Altyapısı</div>
            <h1 class="editorial-title mb-0" style="font-size: 1.75rem;">Hakem, Stadyum &amp; Atama</h1>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <?php if ($hakemMeta): ?>
                <button class="btn btn-primary btn-sm px-3 py-2" type="button" data-bs-toggle="collapse" data-bs-target="#yeniHakemPaneli">
                    <i class="bi bi-plus-lg me-1"></i> Yeni Hakem
                </button>
            <?php endif; ?>
            <?php if ($stadMeta): ?>
                <button class="btn btn-outline-light btn-sm rounded-pill px-3 py-2" type="button" data-bs-toggle="collapse" data-bs-target="#yeniStadyumPaneli">
                    <i class="bi bi-plus-lg me-1"></i> Yeni Stadyum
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
    <?php if ($stadMeta): ?>
        <div class="collapse <?= $aktifDrawer === 'yeniStadyumPaneli' ? 'show' : '' ?>" id="yeniStadyumPaneli">
            <div class="studio-drawer">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h6 class="fw-bold mb-0"><i class="bi bi-building-add me-2 text-primary"></i>Yeni Stadyum Kaydı</h6>
                    <button type="button" class="btn-close small" data-bs-toggle="collapse" data-bs-target="#yeniStadyumPaneli"></button>
                </div>
                <form method="POST" class="row g-3 align-items-end">
                    <input type="hidden" name="islem" value="stadyum_ekle">
                    <input type="hidden" name="aktif_tab" value="stadyumlar">
                    <?php foreach ($stadMeta['sutunlar'] as $sutun):
                        if ($sutun['column_name'] === $stadMeta['pk']) continue;
                        dinamikFormAlaniRender($sutun, $stadMeta);
                    endforeach; ?>
                    <div class="col-md-3 text-md-end">
                        <button type="submit" class="btn btn-primary w-100"><i class="bi bi-check2 me-1"></i> Kaydet</button>
                    </div>
                </form>
            </div>
        </div>

        <div class="collapse" id="duzenleStadyumPaneli">
            <div class="studio-drawer" style="border-left: 4px solid #2d6a4f;">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h6 class="fw-bold mb-0"><i class="bi bi-pencil-square me-2 text-primary"></i>Stadyum Bilgilerini Güncelle</h6>
                    <button type="button" class="btn-close small" data-bs-toggle="collapse" data-bs-target="#duzenleStadyumPaneli"></button>
                </div>
                <form method="POST" class="row g-3 align-items-end">
                    <input type="hidden" name="islem" value="stadyum_guncelle">
                    <input type="hidden" name="aktif_tab" value="stadyumlar">
                    <input type="hidden" name="kayit_id" id="edit_stad_id">
                    <?php foreach ($stadMeta['sutunlar'] as $sutun):
                        if ($sutun['column_name'] === $stadMeta['pk']) continue;
                        dinamikFormAlaniRender($sutun, $stadMeta, 'edit_stad_');
                    endforeach; ?>
                    <div class="col-md-3 text-md-end">
                        <button type="submit" class="btn btn-primary w-100"><i class="bi bi-check2-all me-1"></i> Güncelle</button>
                    </div>
                </form>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($hakemMeta): ?>
        <div class="collapse <?= $aktifDrawer === 'yeniHakemPaneli' ? 'show' : '' ?>" id="yeniHakemPaneli">
            <div class="studio-drawer">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h6 class="fw-bold mb-0"><i class="bi bi-person-plus-fill me-2 text-primary"></i>Yeni Hakem Kaydı</h6>
                    <button type="button" class="btn-close small" data-bs-toggle="collapse" data-bs-target="#yeniHakemPaneli"></button>
                </div>
                <form method="POST" class="row g-3 align-items-end">
                    <input type="hidden" name="islem" value="hakem_ekle">
                    <input type="hidden" name="aktif_tab" value="hakemler">
                    <?php foreach ($hakemMeta['sutunlar'] as $sutun):
                        if ($sutun['column_name'] === $hakemMeta['pk']) continue;
                        dinamikFormAlaniRender($sutun, $hakemMeta);
                    endforeach; ?>
                    <div class="col-md-3 text-md-end">
                        <button type="submit" class="btn btn-primary w-100"><i class="bi bi-check2 me-1"></i> Kaydet</button>
                    </div>
                </form>
            </div>
        </div>

        <div class="collapse" id="duzenleHakemPaneli">
            <div class="studio-drawer" style="border-left: 4px solid #2d6a4f;">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h6 class="fw-bold mb-0"><i class="bi bi-pencil-square me-2 text-primary"></i>Hakem Bilgilerini Güncelle</h6>
                    <button type="button" class="btn-close small" data-bs-toggle="collapse" data-bs-target="#duzenleHakemPaneli"></button>
                </div>
                <form method="POST" class="row g-3 align-items-end">
                    <input type="hidden" name="islem" value="hakem_guncelle">
                    <input type="hidden" name="aktif_tab" value="hakemler">
                    <input type="hidden" name="kayit_id" id="edit_hakem_id">
                    <?php foreach ($hakemMeta['sutunlar'] as $sutun):
                        if ($sutun['column_name'] === $hakemMeta['pk']) continue;
                        dinamikFormAlaniRender($sutun, $hakemMeta, 'edit_hakem_');
                    endforeach; ?>
                    <div class="col-md-3 text-md-end">
                        <button type="submit" class="btn btn-primary w-100"><i class="bi bi-check2-all me-1"></i> Güncelle</button>
                    </div>
                </form>
            </div>
        </div>
    <?php endif; ?>

    <!-- SEKMELER -->
    <ul class="nav nav-pills studio-pills gap-2 mb-4" role="tablist">
        <li class="nav-item" role="presentation">
            <button class="nav-link <?= $aktifTab === 'atama' ? 'active' : '' ?>"
                    data-bs-toggle="pill"
                    data-bs-target="#tab-atama"
                    type="button"
                    role="tab">
                <i class="bi bi-clipboard2-check me-1"></i> MHK Maç Atamaları
                <span class="badge <?= $atanmamisMacSayisi > 0 ? 'bg-warning text-dark' : 'bg-success' ?> ms-1">
                    <?= $atanmamisMacSayisi ?> Bekleyen
                </span>
            </button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link <?= $aktifTab === 'hakemler' ? 'active' : '' ?>"
                    data-bs-toggle="pill"
                    data-bs-target="#tab-hakemler"
                    type="button"
                    role="tab">
                <i class="bi bi-person-badge me-1"></i> Hakem Kadrosu
                <span class="badge bg-secondary ms-1"><?= count($hakemler) ?></span>
            </button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link <?= $aktifTab === 'stadyumlar' ? 'active' : '' ?>"
                    data-bs-toggle="pill"
                    data-bs-target="#tab-stadyumlar"
                    type="button"
                    role="tab">
                <i class="bi bi-building me-1"></i> Stadyumlar
                <span class="badge bg-secondary ms-1"><?= count($stadyumlar) ?></span>
            </button>
        </li>
    </ul>

    <div class="tab-content">

        <!-- SEKME 1: MHK MAÇA HAKEM ATAMA -->
        <div class="tab-pane fade <?= $aktifTab === 'atama' ? 'show active' : '' ?>" id="tab-atama" role="tabpanel">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <span class="text-muted small">Karşılaşmalara hakem ataması yapabilir veya görevlendirmeyi kaldırabilirsin.</span>
                <div class="btn-group btn-group-sm">
                    <a href="?tab=atama&mac_filtre=tumu" class="btn <?= $macFiltre === 'tumu' ? 'btn-primary' : 'btn-outline-secondary' ?>">Tümü (<?= count($maclar) ?>)</a>
                    <a href="?tab=atama&mac_filtre=atanmamis" class="btn <?= $macFiltre === 'atanmamis' ? 'btn-primary' : 'btn-outline-secondary' ?>">Bekleyen (<?= $atanmamisMacSayisi ?>)</a>
                    <a href="?tab=atama&mac_filtre=atanmis" class="btn <?= $macFiltre === 'atanmis' ? 'btn-primary' : 'btn-outline-secondary' ?>">Atanmış (<?= count($maclar) - $atanmamisMacSayisi ?>)</a>
                </div>
            </div>

            <div class="row g-3">
                <?php if (empty($gosterilecekMaclar)): ?>
                    <div class="col-12">
                        <div class="card p-4 text-center text-muted small">Bu filtrede gösterilecek karşılaşma bulunmuyor.</div>
                    </div>
                <?php else: ?>
                    <?php foreach ($gosterilecekMaclar as $m):
                        $mId = (int)$m[$macMeta['pk']];
                        $atamalar = $m['_atamalar'];
                        $stadyumAdi = ($macStadyumKolonu && !empty($m[$macStadyumKolonu]) && isset($stadyumHaritasi[(int)$m[$macStadyumKolonu]]))
                            ? $stadyumHaritasi[(int)$m[$macStadyumKolonu]]
                            : null;
                        $tarihBilgi = !empty($m[$macTarihKolonu]) ? (string)$m[$macTarihKolonu] : 'Tarih Belirtilmedi';
                    ?>
                        <div class="col-md-6">
                            <div class="match-card d-flex flex-column justify-content-between h-100" style="<?= empty($atamalar) ? 'border-top: 3px solid #d97706;' : '' ?>">
                                <div>
                                    <div class="d-flex justify-content-between align-items-start mb-2">
                                        <div>
                                            <div class="fw-bold" style="font-family: 'Outfit', sans-serif; font-size: 1.05rem;">
                                                <?= h($m['ev_adi'] ?? 'Ev Sahibi') ?> <span class="text-muted fw-normal">vs</span> <?= h($m['dep_adi'] ?? 'Deplasman') ?>
                                            </div>
                                            <div class="text-muted" style="font-size: 0.75rem;">
                                                <i class="bi bi-calendar3 me-1"></i><?= h($tarihBilgi) ?>
                                                <?php if ($stadyumAdi): ?> • <i class="bi bi-geo-alt me-1"></i><?= h($stadyumAdi) ?><?php endif; ?>
                                            </div>
                                        </div>
                                        <?php if (!empty($atamalar)): ?>
                                            <span class="badge bg-primary"><?= count($atamalar) ?> Hakem</span>
                                        <?php else: ?>
                                            <span class="badge bg-warning text-dark">Hakem Bekliyor</span>
                                        <?php endif; ?>
                                    </div>

                                    <div class="d-flex flex-wrap gap-1 mb-3">
                                        <?php if (empty($atamalar)): ?>
                                            <span class="text-muted small fst-italic">Henüz hakem görevlendirmesi yapılmadı.</span>
                                        <?php else: ?>
                                            <?php foreach ($atamalar as $at):
                                                $hId = $at['hakem_no'];
                                                $hAd = $hakemHaritasi[$hId]['tam_ad'] ?? ('Hakem #' . $hId);
                                            ?>
                                                <form method="POST" class="d-inline">
                                                    <input type="hidden" name="islem" value="hakem_atama_sil">
                                                    <input type="hidden" name="aktif_tab" value="atama">
                                                    <input type="hidden" name="mac_no" value="<?= $mId ?>">
                                                    <input type="hidden" name="hakem_no" value="<?= $hId ?>">
                                                    <span class="badge bg-light text-dark border d-inline-flex align-items-center gap-1 py-1 px-2">
                                                        <i class="bi bi-person-badge text-primary"></i>
                                                        <span><?= h($hAd) ?></span>
                                                        <?php if ($atamaGorevKolonu !== null && !empty($at['gorev'])): ?>
                                                            <span class="text-muted">(<?= h($at['gorev']) ?>)</span>
                                                        <?php endif; ?>
                                                        <button type="submit" class="btn-close ms-1" style="font-size: 0.55rem;" title="Atamayı kaldır"></button>
                                                    </span>
                                                </form>
                                            <?php endforeach; ?>
                                        <?php endif; ?>
                                    </div>
                                </div>

                                <form method="POST" class="d-flex flex-wrap align-items-center gap-2 pt-2 border-top" style="border-color: #edf2ef !important;">
                                    <input type="hidden" name="islem" value="hakem_ata">
                                    <input type="hidden" name="aktif_tab" value="atama">
                                    <input type="hidden" name="mac_no" value="<?= $mId ?>">

                                    <select name="hakem_no" class="form-select form-select-sm flex-grow-1" style="min-width: 150px;" required>
                                        <option value="">-- Hakem Seç --</option>
                                        <?php foreach ($hakemHaritasi as $hId => $hBilgi): ?>
                                            <option value="<?= $hId ?>"><?= h($hBilgi['etiket']) ?></option>
                                        <?php endforeach; ?>
                                    </select>

                                    <?php if ($atamaGorevKolonu !== null): ?>
                                        <select name="gorev" class="form-select form-select-sm" style="width: auto;">
                                            <?php foreach ($gorevSecenekleri as $gSec): ?>
                                                <option value="<?= h($gSec) ?>"><?= h($gSec) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    <?php endif; ?>

                                    <button type="submit" class="btn btn-soft btn-sm text-nowrap">
                                        <i class="bi bi-plus-lg me-1"></i>Ata
                                    </button>
                                </form>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>

        <!-- SEKME 2: HAKEM KADROSU -->
        <div class="tab-pane fade <?= $aktifTab === 'hakemler' ? 'show active' : '' ?>" id="tab-hakemler" role="tabpanel">
            <?php if ($hakemMeta): ?>
                <div class="card">
                    <div class="card-header bg-white py-3 d-flex flex-wrap justify-content-between align-items-center gap-2 border-0">
                        <span class="fw-bold">MHK Hakem Kadrosu</span>
                        <div class="input-group input-group-sm" style="max-width: 260px;">
                            <span class="input-group-text bg-light border-0"><i class="bi bi-search text-muted"></i></span>
                            <input type="text" class="form-control bg-light border-0" placeholder="Hakem veya klasman ara..." data-live-search data-target="#hakemTabloGovde">
                        </div>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead class="table-dark">
                                <tr>
                                    <?php foreach ($hakemMeta['sutun_adlari'] as $col):
                                        if ($col === $hakemMeta['pk']) continue;
                                    ?>
                                        <th class="text-nowrap"><?= h(sutunEtiketi($col)) ?></th>
                                    <?php endforeach; ?>
                                    <th class="text-nowrap">Görev Yükü</th>
                                    <th class="text-end text-nowrap">İşlem</th>
                                </tr>
                            </thead>
                            <tbody id="hakemTabloGovde">
                                <?php if (empty($hakemler)): ?>
                                    <tr><td colspan="<?= count($hakemMeta['sutun_adlari']) + 1 ?>" class="text-center text-muted py-4 small">Kayıtlı hakem bulunmuyor.</td></tr>
                                <?php else: ?>
                                    <?php foreach ($hakemler as $hk):
                                        $hId = (int)$hk[$hakemMeta['pk']];
                                        $macYuku = $hakemMacSayilari[$hId] ?? 0;
                                    ?>
                                        <tr data-search-item>
                                            <?php foreach ($hakemMeta['sutun_adlari'] as $col):
                                                if ($col === $hakemMeta['pk']) continue;
                                                $val = $hk[$col] ?? null;
                                            ?>
                                                <td>
                                                    <?php if ($col === $hakemAdKolonu || $col === $hakemSoyadKolonu): ?>
                                                        <span class="fw-bold"><?= h($val ?? '-') ?></span>
                                                    <?php elseif ($col === $hakemKlasmanKolonu && $val !== null): ?>
                                                        <span class="badge bg-secondary"><?= h($val) ?></span>
                                                    <?php elseif (is_bool($val) || $val === 't' || $val === 'f'): ?>
                                                        <?php $aktif = ($val === true || $val === 't'); ?>
                                                        <span class="badge <?= $aktif ? 'bg-primary' : 'bg-secondary' ?>"><?= $aktif ? 'Aktif' : 'Pasif' ?></span>
                                                    <?php else: ?>
                                                        <?= h($val ?? '-') ?>
                                                    <?php endif; ?>
                                                </td>
                                            <?php endforeach; ?>
                                            <td><span class="score-pill" style="padding: 0.18rem 0.55rem; font-size: 0.78rem;"><?= $macYuku ?> Maç</span></td>
                                            <td class="text-end text-nowrap">
                                                <button type="button"
                                                        class="btn btn-soft btn-sm me-1"
                                                        onclick='StudioEditor.ac("duzenleHakemPaneli", <?= json_encode($hk, JSON_UNESCAPED_UNICODE) ?>, "edit_hakem_", "edit_hakem_id", <?= $hId ?>)'>
                                                    <i class="bi bi-pencil-square me-1"></i>Düzenle
                                                </button>
                                                <form method="POST" class="d-inline" onsubmit="return confirm('Bu hakem kaydını silmek istediğine emin misin?');">
                                                    <input type="hidden" name="islem" value="hakem_sil">
                                                    <input type="hidden" name="aktif_tab" value="hakemler">
                                                    <input type="hidden" name="kayit_id" value="<?= $hId ?>">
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

        <!-- SEKME 3: STADYUMLAR -->
        <div class="tab-pane fade <?= $aktifTab === 'stadyumlar' ? 'show active' : '' ?>" id="tab-stadyumlar" role="tabpanel">
            <?php if ($stadMeta): ?>
                <div class="card">
                    <div class="card-header bg-white py-3 d-flex flex-wrap justify-content-between align-items-center gap-2 border-0">
                        <span class="fw-bold">Kayıtlı Lig Stadyumları</span>
                        <div class="input-group input-group-sm" style="max-width: 260px;">
                            <span class="input-group-text bg-light border-0"><i class="bi bi-search text-muted"></i></span>
                            <input type="text" class="form-control bg-light border-0" placeholder="Stadyum veya şehir ara..." data-live-search data-target="#stadTabloGovde">
                        </div>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead class="table-dark">
                                <tr>
                                    <?php foreach ($stadMeta['sutun_adlari'] as $col):
                                        if ($col === $stadMeta['pk']) continue;
                                    ?>
                                        <th class="text-nowrap"><?= h(sutunEtiketi($col)) ?></th>
                                    <?php endforeach; ?>
                                    <th class="text-nowrap">Ev Sahibi Kulüp</th>
                                    <th class="text-end text-nowrap">İşlem</th>
                                </tr>
                            </thead>
                            <tbody id="stadTabloGovde">
                                <?php if (empty($stadyumlar)): ?>
                                    <tr><td colspan="<?= count($stadMeta['sutun_adlari']) + 1 ?>" class="text-center text-muted py-4 small">Kayıtlı stadyum bulunmuyor.</td></tr>
                                <?php else: ?>
                                    <?php foreach ($stadyumlar as $st):
                                        $sId = (int)$st[$stadMeta['pk']];
                                        $kulupSayi = $stadyumKulupSayilari[$sId] ?? 0;
                                    ?>
                                        <tr data-search-item>
                                            <?php foreach ($stadMeta['sutun_adlari'] as $col):
                                                if ($col === $stadMeta['pk']) continue;
                                                $val = $st[$col] ?? null;
                                            ?>
                                                <td>
                                                    <?php if ($col === $stadAdKolonu): ?>
                                                        <span class="fw-bold"><?= h($val ?? '-') ?></span>
                                                    <?php elseif ($col === 'kapasite' && $val !== null): ?>
                                                        <span class="score-pill" style="padding: 0.18rem 0.55rem; font-size: 0.78rem;">
                                                            <?= number_format((int)$val, 0, ',', '.') ?> Kişi
                                                        </span>
                                                    <?php else: ?>
                                                        <?= h($val ?? '-') ?>
                                                    <?php endif; ?>
                                                </td>
                                            <?php endforeach; ?>
                                            <td><span class="badge bg-secondary"><?= $kulupSayi ?> Kulüp</span></td>
                                            <td class="text-end text-nowrap">
                                                <button type="button"
                                                        class="btn btn-soft btn-sm me-1"
                                                        onclick='StudioEditor.ac("duzenleStadyumPaneli", <?= json_encode($st, JSON_UNESCAPED_UNICODE) ?>, "edit_stad_", "edit_stad_id", <?= $sId ?>)'>
                                                    <i class="bi bi-pencil-square me-1"></i>Düzenle
                                                </button>
                                                <form method="POST" class="d-inline" onsubmit="return confirm('Bu stadyumu silmek istediğine emin misin?');">
                                                    <input type="hidden" name="islem" value="stadyum_sil">
                                                    <input type="hidden" name="aktif_tab" value="stadyumlar">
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
            <?php endif; ?>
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