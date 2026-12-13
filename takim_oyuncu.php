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
        SELECT column_name, data_type, is_nullable, column_default, is_identity, identity_generation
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

function tabloMetaHazirla(PDO $pdo, ?string $tabloAdi, string $mod = 'base'): ?array {
    if (!$tabloAdi) return null;
    $sutunlar = tabloSutunlariGetir($pdo, $tabloAdi);
    $pkKolonlari = tabloPkKolonlariGetir($pdo, $tabloAdi, $sutunlar);
    return [
        'tablo' => $tabloAdi,
        'mod' => $mod,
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
        'kurulus_yili' => 'Kuruluş Yılı',
        'sehir' => 'Şehir',
        'baskan' => 'Kulüp Başkanı',
        'teknik_direktor' => 'Teknik Direktör',
        'stadyum_no' => 'İç Saha Stadyumu',
        'takim_no' => 'Kulüp',
        'aktif_mi' => 'Ligde Aktif mi?',
        'forma_no' => 'Forma No',
        'forma_numarasi' => 'Forma No',
        'mevki' => 'Mevki / Pozisyon',
        'pozisyon' => 'Mevki / Pozisyon',
        'dogum_tarihi' => 'Doğum Tarihi',
        'uyruk' => 'Uyruk',
        'boy' => 'Boy (cm)',
        'kilo' => 'Kilo (kg)',
        'maas' => 'Yıllık Maaş (€)',
        'yillik_maas' => 'Yıllık Maaş (€)',
        'piyasa_degeri' => 'Piyasa Değeri (€)',
        'bonservis_bedeli' => 'Bonservis Değeri (€)',
        'sozlesme_bitis' => 'Sözleşme Bitiş',
        'sozlesme_bitis_tarihi' => 'Sözleşme Bitiş',
        'sozlesme_suresi' => 'Sözleşme Süresi (Yıl)',
        'lisans_no' => 'Lisans Numarası',
        'amator_lisans_no' => 'Amatör Lisans No',
        'okul_adi' => 'Eğitim Kurumu / Okul',
        'okul' => 'Eğitim Kurumu / Okul',
        'yas_kategorisi' => 'Yaş Kategorisi',
        'oyuncu_turu' => 'Oyuncu Türü',
        'lisans_turu' => 'Lisans Türü',
        'statu' => 'Lisans Statüsü'
    ];
    return $harita[$col] ?? mb_convert_case(str_replace('_', ' ', $col), MB_CASE_TITLE, 'UTF-8');
}

function postDegeriHazirla(array $sutun, mixed $ham): array {
    $tip = $sutun['data_type'];
    if ($tip === 'boolean') {
        return [filter_var($ham, FILTER_VALIDATE_BOOLEAN), PDO::PARAM_BOOL];
    }
    if (in_array($tip, ['integer', 'bigint', 'smallint'], true)) {
        return [(int)$ham, PDO::PARAM_INT];
    }
    return [trim((string)$ham), PDO::PARAM_STR];
}

$tumTablolar  = mevcutTablolariGetir($pdo);
$stadyumTablo = tabloBul($tumTablolar, ['Stadyum', 'Saha']);

$takimMeta  = tabloMetaHazirla($pdo, 'Takimlar');
$oyuncuMeta = tabloMetaHazirla($pdo, 'Oyuncular');
$stadMeta   = tabloMetaHazirla($pdo, $stadyumTablo);

// 1) PostgreSQL Native Kalıtım (INHERITS) çocuk tablolarını doğrudan sistem kataloğundan bul
$kalitimCocuklari = $pdo->query("
    SELECT c.relname
    FROM pg_inherits i
    JOIN pg_class c ON i.inhrelid = c.oid
    JOIN pg_class p ON i.inhparent = p.oid
    JOIN pg_namespace n ON c.relnamespace = n.oid
    WHERE p.relname = 'Oyuncular' AND n.nspname = 'public'
    ORDER BY c.relname
")->fetchAll(PDO::FETCH_COLUMN);

// 2) Eğer INHERITS yoksa, PK'sı doğrudan Oyuncular(oyuncu_no)'ya bağlı 1-1 IS-A alt tablolarını bul
$fkAltTablolar = [];
if (empty($kalitimCocuklari)) {
    $stmtSub = $pdo->query("
        SELECT cl.relname AS tablo_adi
        FROM pg_constraint c
        JOIN pg_class cl ON c.conrelid = cl.oid
        JOIN pg_class fcl ON c.confrelid = fcl.oid
        JOIN pg_namespace n ON cl.relnamespace = n.oid
        WHERE c.contype = 'f' AND fcl.relname = 'Oyuncular' AND n.nspname = 'public'
    ");
    foreach ($stmtSub->fetchAll(PDO::FETCH_COLUMN) as $adayTablo) {
        $adaySutunlar = tabloSutunlariGetir($pdo, $adayTablo);
        $adayPk = tabloPkKolonlariGetir($pdo, $adayTablo, $adaySutunlar);
        if (count($adayPk) === 1 && $adayPk[0] === $oyuncuMeta['pk']) {
            $fkAltTablolar[] = $adayTablo;
        }
    }
}

$proMeta = null;
$amatorMeta = null;

foreach ($kalitimCocuklari as $cTablo) {
    if (preg_match('/prof/iu', $cTablo)) {
        $proMeta = tabloMetaHazirla($pdo, $cTablo, 'inherits');
    } elseif (preg_match('/(amator|amatör)/iu', $cTablo)) {
        $amatorMeta = tabloMetaHazirla($pdo, $cTablo, 'inherits');
    }
}

foreach ($fkAltTablolar as $fTablo) {
    if ($proMeta === null && preg_match('/prof/iu', $fTablo)) {
        $proMeta = tabloMetaHazirla($pdo, $fTablo, 'fk_subtype');
    } elseif ($amatorMeta === null && preg_match('/(amator|amatör)/iu', $fTablo)) {
        $amatorMeta = tabloMetaHazirla($pdo, $fTablo, 'fk_subtype');
    }
}

// 3) Alt tablo yoksa Oyuncular üzerinde tür/statü sütunu var mı kontrol et
$turKolonu = null;
if ($proMeta === null && $amatorMeta === null) {
    foreach ($oyuncuMeta['sutun_adlari'] as $col) {
        if (preg_match('/(oyuncu_tur|lisans_tur|statu|tur|tip|kategori)/iu', $col)) {
            $turKolonu = $col;
            break;
        }
    }
}

$adKolonu    = in_array('adi', $oyuncuMeta['sutun_adlari'], true) ? 'adi' : 'ad';
$soyadKolonu = in_array('soyadi', $oyuncuMeta['sutun_adlari'], true) ? 'soyadi' : 'soyad';
$formaKolonu = in_array('forma_no', $oyuncuMeta['sutun_adlari'], true) ? 'forma_no' : (in_array('forma_numarasi', $oyuncuMeta['sutun_adlari'], true) ? 'forma_numarasi' : null);
$mevkiKolonu = in_array('mevki', $oyuncuMeta['sutun_adlari'], true) ? 'mevki' : (in_array('pozisyon', $oyuncuMeta['sutun_adlari'], true) ? 'pozisyon' : null);

$amatorEkSutunlar = $amatorMeta
    ? array_values(array_filter($amatorMeta['sutunlar'], fn($s) => !in_array($s['column_name'], $oyuncuMeta['sutun_adlari'], true)))
    : [];
$proEkSutunlar = $proMeta
    ? array_values(array_filter($proMeta['sutunlar'], fn($s) => !in_array($s['column_name'], $oyuncuMeta['sutun_adlari'], true)))
    : [];

// POST İŞLEMLERİ (TAKIM & OYUNCU EKLEME / GÜNCELLEME / SİLME)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $islem = $_POST['islem'] ?? '';

    try {
        // 1. TAKIM EKLE
        if ($islem === 'takim_ekle') {
            $aktifDrawer = 'yeniTakimPaneli';
            $kolonlar = [];
            $paramlar = [];
            $degerler = [];

            foreach ($takimMeta['sutunlar'] as $sutun) {
                $col = $sutun['column_name'];
                $bosOlabilir = ($sutun['is_nullable'] === 'YES');

                if ($col === $takimMeta['pk']) {
                    if (!otomatikDegerUretiyorMu($sutun)) {
                        $yeniId = (int)$pdo->query('SELECT COALESCE(MAX("' . $col . '"), 0) + 1 FROM "Takimlar"')->fetchColumn();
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

            $sql = 'INSERT INTO "Takimlar" (' . implode(', ', $kolonlar) . ') VALUES (' . implode(', ', $paramlar) . ')';
            $stmt = $pdo->prepare($sql);
            foreach ($degerler as $k => [$v, $t]) {
                $stmt->bindValue($k, $v, $t);
            }
            $stmt->execute();

            $aktifDrawer = null;
            $mesaj = "Yeni kulüp lig sistemine eklendi.";
        }

        // 2. TAKIM GÜNCELLE
        elseif ($islem === 'takim_guncelle') {
            $takimId = (int)$_POST['kayit_id'];
            $setParcalar = [];
            $degerler = [':pk_id' => [$takimId, PDO::PARAM_INT]];

            foreach ($takimMeta['sutunlar'] as $sutun) {
                $col = $sutun['column_name'];
                if ($col === $takimMeta['pk']) continue;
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
                $sql = 'UPDATE "Takimlar" SET ' . implode(', ', $setParcalar) . ' WHERE "' . $takimMeta['pk'] . '" = :pk_id';
                $stmt = $pdo->prepare($sql);
                foreach ($degerler as $k => [$v, $t]) {
                    $stmt->bindValue($k, $v, $t);
                }
                $stmt->execute();
                $mesaj = "Kulüp bilgileri güncellendi.";
            }
        }

        // 3. TAKIM SİL
        elseif ($islem === 'takim_sil') {
            $stmt = $pdo->prepare('DELETE FROM "Takimlar" WHERE "' . $takimMeta['pk'] . '" = :id');
            $stmt->execute([':id' => (int)$_POST['kayit_id']]);
            $mesaj = "Kulüp kaydı silindi.";
        }

        // 4. OYUNCU EKLE (INHERITS + FK SUBTYPE + DİSKRİMİNATÖR DESTEKLİ)
        elseif ($islem === 'oyuncu_ekle') {
            $aktifDrawer = 'yeniOyuncuPaneli';
            $statu = $_POST['oyuncu_statu'] ?? 'genel';
            $pk = $oyuncuMeta['pk'];

            $secilenAltMeta = null;
            if ($statu === 'profesyonel' && $proMeta) $secilenAltMeta = $proMeta;
            elseif ($statu === 'amator' && $amatorMeta) $secilenAltMeta = $amatorMeta;

            $pdo->beginTransaction();

            // A) Native PostgreSQL INHERITS ise doğrudan çocuk tabloya INSERT at
            if ($secilenAltMeta && $secilenAltMeta['mod'] === 'inherits') {
                $kolonlar = [];
                $paramlar = [];
                $degerler = [];

                foreach ($secilenAltMeta['sutunlar'] as $sutun) {
                    $col = $sutun['column_name'];
                    $bosOlabilir = ($sutun['is_nullable'] === 'YES');

                    if ($col === $pk) {
                        if (!otomatikDegerUretiyorMu($sutun)) {
                            $yeniId = (int)$pdo->query('SELECT COALESCE(MAX("' . $pk . '"), 0) + 1 FROM "Oyuncular"')->fetchColumn();
                            $kolonlar[] = '"' . $pk . '"';
                            $paramlar[] = ':' . $pk;
                            $degerler[':' . $pk] = [$yeniId, PDO::PARAM_INT];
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

                $sql = 'INSERT INTO "' . $secilenAltMeta['tablo'] . '" (' . implode(', ', $kolonlar) . ') VALUES (' . implode(', ', $paramlar) . ')';
                $stmt = $pdo->prepare($sql);
                foreach ($degerler as $k => [$v, $t]) {
                    $stmt->bindValue($k, $v, $t);
                }
                $stmt->execute();
            }
            // B) Standart kayıt veya FK Subtype (IS-A) ise önce "Oyuncular"a ekle, sonra alt tabloya ekle
            else {
                $kolonlar = [];
                $paramlar = [];
                $degerler = [];
                $manuelId = null;

                foreach ($oyuncuMeta['sutunlar'] as $sutun) {
                    $col = $sutun['column_name'];
                    $bosOlabilir = ($sutun['is_nullable'] === 'YES');

                    if ($col === $pk) {
                        if (!otomatikDegerUretiyorMu($sutun)) {
                            $manuelId = (int)$pdo->query('SELECT COALESCE(MAX("' . $pk . '"), 0) + 1 FROM "Oyuncular"')->fetchColumn();
                            $kolonlar[] = '"' . $pk . '"';
                            $paramlar[] = ':' . $pk;
                            $degerler[':' . $pk] = [$manuelId, PDO::PARAM_INT];
                        }
                        continue;
                    }

                    $ham = $_POST[$col] ?? null;
                    if ($col === $turKolonu && ($ham === '' || $ham === null)) {
                        $ham = $statu === 'profesyonel' ? 'Profesyonel' : ($statu === 'amator' ? 'Amatör' : $ham);
                    }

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

                $sql = 'INSERT INTO "Oyuncular" (' . implode(', ', $kolonlar) . ') VALUES (' . implode(', ', $paramlar) . ') RETURNING "' . $pk . '"';
                $stmt = $pdo->prepare($sql);
                foreach ($degerler as $k => [$v, $t]) {
                    $stmt->bindValue($k, $v, $t);
                }
                $stmt->execute();
                $eklenenOyuncuId = (int)$stmt->fetchColumn();
                if ($eklenenOyuncuId <= 0 && $manuelId !== null) {
                    $eklenenOyuncuId = $manuelId;
                }

                if ($secilenAltMeta && $secilenAltMeta['mod'] === 'fk_subtype' && $eklenenOyuncuId > 0) {
                    $altKolonlar = ['"' . $pk . '"'];
                    $altParamlar = [':' . $pk];
                    $altDegerler = [':' . $pk => [$eklenenOyuncuId, PDO::PARAM_INT]];

                    $ekSutunlar = ($statu === 'profesyonel') ? $proEkSutunlar : $amatorEkSutunlar;
                    foreach ($ekSutunlar as $sutun) {
                        $col = $sutun['column_name'];
                        $bosOlabilir = ($sutun['is_nullable'] === 'YES');
                        $ham = $_POST[$col] ?? null;

                        if ($ham === '' || $ham === null) {
                            if ($bosOlabilir) {
                                $altKolonlar[] = '"' . $col . '"';
                                $altParamlar[] = ':' . $col;
                                $altDegerler[':' . $col] = [null, PDO::PARAM_NULL];
                            }
                            continue;
                        }

                        $altKolonlar[] = '"' . $col . '"';
                        $altParamlar[] = ':' . $col;
                        $altDegerler[':' . $col] = postDegeriHazirla($sutun, $ham);
                    }

                    $sqlAlt = 'INSERT INTO "' . $secilenAltMeta['tablo'] . '" (' . implode(', ', $altKolonlar) . ') VALUES (' . implode(', ', $altParamlar) . ')';
                    $stmtAlt = $pdo->prepare($sqlAlt);
                    foreach ($altDegerler as $k => [$v, $t]) {
                        $stmtAlt->bindValue($k, $v, $t);
                    }
                    $stmtAlt->execute();
                }
            }

            $pdo->commit();
            $aktifDrawer = null;
            $statuLabel = $statu === 'profesyonel' ? 'Profesyonel' : ($statu === 'amator' ? 'Amatör' : 'Standart');
            $mesaj = "Futbolcu ({$statuLabel}) kadroya kaydedildi.";
        }

        // 5. OYUNCU GÜNCELLE (STATÜ DEĞİŞİMİ + ALT TABLO SENKRONİZASYONU)
        elseif ($islem === 'oyuncu_guncelle') {
            $oyuncuId = (int)$_POST['kayit_id'];
            $yeniStatu = $_POST['oyuncu_statu'] ?? 'genel';
            $eskiStatu = $_POST['eski_statu'] ?? 'genel';
            $pk = $oyuncuMeta['pk'];

            $pdo->beginTransaction();

            // Ana tablo sütunlarını güncelle
            $setAna = [];
            $valAna = [':pk_id' => [$oyuncuId, PDO::PARAM_INT]];
            foreach ($oyuncuMeta['sutunlar'] as $sutun) {
                $col = $sutun['column_name'];
                if ($col === $pk) continue;
                $bosOlabilir = ($sutun['is_nullable'] === 'YES');
                $ham = $_POST[$col] ?? null;

                if ($col === $turKolonu && ($ham === '' || $ham === null)) {
                    $ham = $yeniStatu === 'profesyonel' ? 'Profesyonel' : ($yeniStatu === 'amator' ? 'Amatör' : $ham);
                }

                if ($ham === '' || $ham === null) {
                    if ($bosOlabilir) {
                        $setAna[] = '"' . $col . '" = :' . $col;
                        $valAna[':' . $col] = [null, PDO::PARAM_NULL];
                    }
                    continue;
                }

                $setAna[] = '"' . $col . '" = :' . $col;
                $valAna[':' . $col] = postDegeriHazirla($sutun, $ham);
            }

            if (!empty($setAna)) {
                $sqlAna = 'UPDATE "Oyuncular" SET ' . implode(', ', $setAna) . ' WHERE "' . $pk . '" = :pk_id';
                $stmt = $pdo->prepare($sqlAna);
                foreach ($valAna as $k => [$v, $t]) {
                    $stmt->bindValue($k, $v, $t);
                }
                $stmt->execute();
            }

            $hedefAltMeta = null;
            $hedefEkSutunlar = [];
            if ($yeniStatu === 'profesyonel' && $proMeta) {
                $hedefAltMeta = $proMeta;
                $hedefEkSutunlar = $proEkSutunlar;
            } elseif ($yeniStatu === 'amator' && $amatorMeta) {
                $hedefAltMeta = $amatorMeta;
                $hedefEkSutunlar = $amatorEkSutunlar;
            }

            // FK Subtype (IS-A) ise alt tablo kayıtlarını senkronize et
            if (($proMeta && $proMeta['mod'] === 'fk_subtype') || ($amatorMeta && $amatorMeta['mod'] === 'fk_subtype')) {
                if ($proMeta && $yeniStatu !== 'profesyonel') {
                    $pdo->prepare('DELETE FROM "' . $proMeta['tablo'] . '" WHERE "' . $pk . '" = :id')->execute([':id' => $oyuncuId]);
                }
                if ($amatorMeta && $yeniStatu !== 'amator') {
                    $pdo->prepare('DELETE FROM "' . $amatorMeta['tablo'] . '" WHERE "' . $pk . '" = :id')->execute([':id' => $oyuncuId]);
                }

                if ($hedefAltMeta && $hedefAltMeta['mod'] === 'fk_subtype') {
                    $varMiStmt = $pdo->prepare('SELECT 1 FROM "' . $hedefAltMeta['tablo'] . '" WHERE "' . $pk . '" = :id');
                    $varMiStmt->execute([':id' => $oyuncuId]);
                    $kayitVar = (bool)$varMiStmt->fetchColumn();

                    if ($kayitVar) {
                        $setAlt = [];
                        $valAlt = [':pk_id' => [$oyuncuId, PDO::PARAM_INT]];
                        foreach ($hedefEkSutunlar as $sutun) {
                            $col = $sutun['column_name'];
                            $bosOlabilir = ($sutun['is_nullable'] === 'YES');
                            $ham = $_POST[$col] ?? null;
                            if ($ham === '' || $ham === null) {
                                if ($bosOlabilir) {
                                    $setAlt[] = '"' . $col . '" = :' . $col;
                                    $valAlt[':' . $col] = [null, PDO::PARAM_NULL];
                                }
                                continue;
                            }
                            $setAlt[] = '"' . $col . '" = :' . $col;
                            $valAlt[':' . $col] = postDegeriHazirla($sutun, $ham);
                        }
                        if (!empty($setAlt)) {
                            $stmtAlt = $pdo->prepare('UPDATE "' . $hedefAltMeta['tablo'] . '" SET ' . implode(', ', $setAlt) . ' WHERE "' . $pk . '" = :pk_id');
                            foreach ($valAlt as $k => [$v, $t]) {
                                $stmtAlt->bindValue($k, $v, $t);
                            }
                            $stmtAlt->execute();
                        }
                    } else {
                        $altKol = ['"' . $pk . '"'];
                        $altPar = [':' . $pk];
                        $altVal = [':' . $pk => [$oyuncuId, PDO::PARAM_INT]];
                        foreach ($hedefEkSutunlar as $sutun) {
                            $col = $sutun['column_name'];
                            $bosOlabilir = ($sutun['is_nullable'] === 'YES');
                            $ham = $_POST[$col] ?? null;
                            if ($ham === '' || $ham === null) {
                                if ($bosOlabilir) {
                                    $altKol[] = '"' . $col . '"';
                                    $altPar[] = ':' . $col;
                                    $altVal[':' . $col] = [null, PDO::PARAM_NULL];
                                }
                                continue;
                            }
                            $altKol[] = '"' . $col . '"';
                            $altPar[] = ':' . $col;
                            $altVal[':' . $col] = postDegeriHazirla($sutun, $ham);
                        }
                        $stmtAlt = $pdo->prepare('INSERT INTO "' . $hedefAltMeta['tablo'] . '" (' . implode(', ', $altKol) . ') VALUES (' . implode(', ', $altPar) . ')');
                        foreach ($altVal as $k => [$v, $t]) {
                            $stmtAlt->bindValue($k, $v, $t);
                        }
                        $stmtAlt->execute();
                    }
                }
            }
            // Native PostgreSQL INHERITS ise
            elseif ($hedefAltMeta && $hedefAltMeta['mod'] === 'inherits') {
                if ($eskiStatu === $yeniStatu && !empty($hedefEkSutunlar)) {
                    $setAlt = [];
                    $valAlt = [':pk_id' => [$oyuncuId, PDO::PARAM_INT]];
                    foreach ($hedefEkSutunlar as $sutun) {
                        $col = $sutun['column_name'];
                        $bosOlabilir = ($sutun['is_nullable'] === 'YES');
                        $ham = $_POST[$col] ?? null;
                        if ($ham === '' || $ham === null) {
                            if ($bosOlabilir) {
                                $setAlt[] = '"' . $col . '" = :' . $col;
                                $valAlt[':' . $col] = [null, PDO::PARAM_NULL];
                            }
                            continue;
                        }
                        $setAlt[] = '"' . $col . '" = :' . $col;
                        $valAlt[':' . $col] = postDegeriHazirla($sutun, $ham);
                    }
                    if (!empty($setAlt)) {
                        $stmtAlt = $pdo->prepare('UPDATE "' . $hedefAltMeta['tablo'] . '" SET ' . implode(', ', $setAlt) . ' WHERE "' . $pk . '" = :pk_id');
                        foreach ($valAlt as $k => [$v, $t]) {
                            $stmtAlt->bindValue($k, $v, $t);
                        }
                        $stmtAlt->execute();
                    }
                } elseif ($eskiStatu !== $yeniStatu) {
                    // Mevcut satırı okuyup yeni çocuk tabloya taşı
                    $mevcutSatirStmt = $pdo->prepare('SELECT * FROM "Oyuncular" WHERE "' . $pk . '" = :id');
                    $mevcutSatirStmt->execute([':id' => $oyuncuId]);
                    $mevcutSatir = $mevcutSatirStmt->fetch(PDO::FETCH_ASSOC);

                    if ($mevcutSatir) {
                        if ($eskiStatu === 'profesyonel' && $proMeta) {
                            $pdo->prepare('DELETE FROM ONLY "' . $proMeta['tablo'] . '" WHERE "' . $pk . '" = :id')->execute([':id' => $oyuncuId]);
                        } elseif ($eskiStatu === 'amator' && $amatorMeta) {
                            $pdo->prepare('DELETE FROM ONLY "' . $amatorMeta['tablo'] . '" WHERE "' . $pk . '" = :id')->execute([':id' => $oyuncuId]);
                        } else {
                            $pdo->prepare('DELETE FROM ONLY "Oyuncular" WHERE "' . $pk . '" = :id')->execute([':id' => $oyuncuId]);
                        }

                        $insKol = [];
                        $insPar = [];
                        $insVal = [];
                        foreach ($hedefAltMeta['sutunlar'] as $sutun) {
                            $col = $sutun['column_name'];
                            $bosOlabilir = ($sutun['is_nullable'] === 'YES');
                            $ham = ($col === $pk) ? $oyuncuId : ($_POST[$col] ?? ($mevcutSatir[$col] ?? null));
                            if ($ham === '' || $ham === null) {
                                if ($bosOlabilir) {
                                    $insKol[] = '"' . $col . '"';
                                    $insPar[] = ':' . $col;
                                    $insVal[':' . $col] = [null, PDO::PARAM_NULL];
                                }
                                continue;
                            }
                            $insKol[] = '"' . $col . '"';
                            $insPar[] = ':' . $col;
                            $insVal[':' . $col] = postDegeriHazirla($sutun, $ham);
                        }
                        $stmtMove = $pdo->prepare('INSERT INTO "' . $hedefAltMeta['tablo'] . '" (' . implode(', ', $insKol) . ') VALUES (' . implode(', ', $insPar) . ')');
                        foreach ($insVal as $k => [$v, $t]) {
                            $stmtMove->bindValue($k, $v, $t);
                        }
                        $stmtMove->execute();
                    }
                }
            }

            $pdo->commit();
            $mesaj = "Futbolcu bilgileri ve lisans statüsü güncellendi.";
        }

        // 6. OYUNCU SİL
        elseif ($islem === 'oyuncu_sil') {
            $stmt = $pdo->prepare('DELETE FROM "Oyuncular" WHERE "' . $oyuncuMeta['pk'] . '" = :id');
            $stmt->execute([':id' => (int)$_POST['kayit_id']]);
            $mesaj = "Futbolcu kaydı silindi.";
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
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
$stadyumlar = [];
$stadyumHaritasi = [];
if ($stadMeta) {
    $stadAdCol = in_array('stadyum_adi', $stadMeta['sutun_adlari'], true) ? 'stadyum_adi' : (in_array('adi', $stadMeta['sutun_adlari'], true) ? 'adi' : ($stadMeta['sutun_adlari'][1] ?? 'stadyum_adi'));
    $stadyumlar = $pdo->query('SELECT * FROM "' . $stadMeta['tablo'] . '" ORDER BY "' . $stadAdCol . '" ASC')->fetchAll(PDO::FETCH_ASSOC);
    foreach ($stadyumlar as $s) {
        $stadyumHaritasi[(int)$s[$stadMeta['pk']]] = $s[$stadAdCol] ?? ('Stadyum #' . $s[$stadMeta['pk']]);
    }
}

$takimlar = $pdo->query('SELECT * FROM "Takimlar" ORDER BY aktif_mi DESC, adi ASC')->fetchAll(PDO::FETCH_ASSOC);
$aktifTakimSayisi = 0;
foreach ($takimlar as $t) {
    if (($t['aktif_mi'] ?? true) === true || ($t['aktif_mi'] ?? '') === 't') {
        $aktifTakimSayisi++;
    }
}

// Oyuncuları kalıtım ve alt tablo bilgileriyle çek
$pk = $oyuncuMeta['pk'];
$selectParcalari = ['o.*', 't.adi AS takim_adi', 'p.relname AS kaynak_tablo'];
$joinParcalari = [
    'JOIN pg_class p ON o.tableoid = p.oid',
    'LEFT JOIN "Takimlar" t ON o.takim_no = t.takim_no'
];

if ($proMeta) {
    $selectParcalari[] = 'pro."' . $pk . '" AS _pro_pk';
    foreach ($proEkSutunlar as $s) {
        $selectParcalari[] = 'pro."' . $s['column_name'] . '"';
    }
    $onlyPro = $proMeta['mod'] === 'inherits' ? 'ONLY ' : '';
    $joinParcalari[] = 'LEFT JOIN ' . $onlyPro . '"' . $proMeta['tablo'] . '" pro ON o."' . $pk . '" = pro."' . $pk . '"';
}
if ($amatorMeta) {
    $selectParcalari[] = 'amt."' . $pk . '" AS _amator_pk';
    foreach ($amatorEkSutunlar as $s) {
        $selectParcalari[] = 'amt."' . $s['column_name'] . '"';
    }
    $onlyAmt = $amatorMeta['mod'] === 'inherits' ? 'ONLY ' : '';
    $joinParcalari[] = 'LEFT JOIN ' . $onlyAmt . '"' . $amatorMeta['tablo'] . '" amt ON o."' . $pk . '" = amt."' . $pk . '"';
}

$oyuncular = $pdo->query('
    SELECT ' . implode(', ', $selectParcalari) . '
    FROM "Oyuncular" o
    ' . implode("\n", $joinParcalari) . '
    ORDER BY t.adi ASC, o."' . $adKolonu . '" ASC
')->fetchAll(PDO::FETCH_ASSOC);

$kadroSayilari = [];
$proSayisi = 0;
$amatorSayisi = 0;

foreach ($oyuncular as &$o) {
    if (!empty($o['takim_no'])) {
        $tId = (int)$o['takim_no'];
        $kadroSayilari[$tId] = ($kadroSayilari[$tId] ?? 0) + 1;
    }

    $cozulenStatu = 'genel';
    if ($proMeta && (($proMeta['mod'] === 'inherits' && ($o['kaynak_tablo'] ?? '') === $proMeta['tablo']) || ($o['_pro_pk'] ?? null) !== null)) {
        $cozulenStatu = 'profesyonel';
        $proSayisi++;
    } elseif ($amatorMeta && (($amatorMeta['mod'] === 'inherits' && ($o['kaynak_tablo'] ?? '') === $amatorMeta['tablo']) || ($o['_amator_pk'] ?? null) !== null)) {
        $cozulenStatu = 'amator';
        $amatorSayisi++;
    } elseif ($turKolonu !== null && !empty($o[$turKolonu])) {
        if (preg_match('/prof/iu', (string)$o[$turKolonu])) {
            $cozulenStatu = 'profesyonel';
            $proSayisi++;
        } elseif (preg_match('/(amator|amatör)/iu', (string)$o[$turKolonu])) {
            $cozulenStatu = 'amator';
            $amatorSayisi++;
        }
    }
    $o['_resolved_statu'] = $cozulenStatu;
}
unset($o);

$statuSecimiVarMi = ($proMeta !== null || $amatorMeta !== null || $turKolonu !== null);

function takimKisaltma(string $ad): string {
    $temiz = mb_strtoupper(trim($ad), 'UTF-8');
    if (str_starts_with($temiz, 'BEŞ')) return 'BJK';
    if (str_starts_with($temiz, 'FEN')) return 'FB';
    if (str_starts_with($temiz, 'GAL')) return 'GS';
    if (str_starts_with($temiz, 'TRA')) return 'TS';
    return mb_substr($temiz, 0, 3, 'UTF-8');
}

function formAlaniCiz(array $sutun, array $meta, array $takimlar, array $stadyumHaritasi, string $idOnEki = '', string $ekSinif = ''): void {
    $col = $sutun['column_name'];
    $tip = $sutun['data_type'];
    $zorunlu = ($sutun['is_nullable'] === 'NO' && !otomatikDegerUretiyorMu($sutun)) ? 'required' : '';
    $fkTablo = $meta['fks'][$col] ?? null;
    $checks = $meta['checks'][$col] ?? null;
    $idAttr = $idOnEki !== '' ? ' id="' . h($idOnEki . $col) . '"' : '';
    $reqAttr = $zorunlu ? ' required data-was-required="1"' : '';
    ?>
    <div class="col-md-3 <?= h($ekSinif) ?>">
        <label class="form-label"><?= h(sutunEtiketi($col)) ?></label>
        <?php if ($col === 'takim_no' || $fkTablo === 'Takimlar'): ?>
            <select name="<?= h($col) ?>"<?= $idAttr ?> class="form-select"<?= $reqAttr ?>>
                <?php if (!$zorunlu): ?><option value="">-- Kulüpsüz / Serbest --</option><?php endif; ?>
                <?php foreach ($takimlar as $t): ?>
                    <option value="<?= (int)$t['takim_no'] ?>"><?= h($t['adi']) ?></option>
                <?php endforeach; ?>
            </select>
        <?php elseif ($col === 'stadyum_no' || ($fkTablo && stripos($fkTablo, 'Stadyum') !== false)): ?>
            <select name="<?= h($col) ?>"<?= $idAttr ?> class="form-select"<?= $reqAttr ?>>
                <option value="">-- Stadyum Seçilmedi --</option>
                <?php foreach ($stadyumHaritasi as $sId => $sAd): ?>
                    <option value="<?= $sId ?>"><?= h($sAd) ?></option>
                <?php endforeach; ?>
            </select>
        <?php elseif (!empty($checks)): ?>
            <select name="<?= h($col) ?>"<?= $idAttr ?> class="form-select"<?= $reqAttr ?>>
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
            <input type="date" name="<?= h($col) ?>"<?= $idAttr ?> class="form-control"<?= $reqAttr ?>>
        <?php elseif (in_array($tip, ['integer', 'bigint', 'smallint', 'numeric', 'decimal', 'real', 'double precision'], true)): ?>
            <input type="number" step="any" min="0" name="<?= h($col) ?>"<?= $idAttr ?> class="form-control"<?= $reqAttr ?>>
        <?php else: ?>
            <input type="text" name="<?= h($col) ?>"<?= $idAttr ?> class="form-control"<?= $reqAttr ?>>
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
    <title>Takımlar & Oyuncular - Lig Stüdyosu</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link rel="stylesheet" href="style.css">
</head>
<body>

<?php include 'navbar.php'; ?>

<div class="studio-container pb-5">

    <div class="editorial-header">
        <div>
            <div class="editorial-eyebrow"><i class="bi bi-shield-shaded me-1"></i> Kulüp Sicili &amp; Kadro Mühendisliği</div>
            <h1 class="editorial-title">Takımlar &amp; Oyuncular</h1>
            <p class="editorial-subtitle">Lig kulüplerini ve profesyonel/amatör futbolcu lisanslarını ekle, güncelle veya anlık ara.</p>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <button class="btn btn-outline-light rounded-pill px-3" type="button" data-bs-toggle="collapse" data-bs-target="#yeniTakimPaneli">
                <i class="bi bi-shield-plus me-1"></i> Yeni Kulüp
            </button>
            <button class="btn btn-primary" type="button" data-bs-toggle="collapse" data-bs-target="#yeniOyuncuPaneli">
                <i class="bi bi-person-plus-fill me-1"></i> Yeni Futbolcu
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

    <!-- ÇEKMECE 1: YENİ KULÜP EKLE -->
    <div class="collapse <?= $aktifDrawer === 'yeniTakimPaneli' ? 'show' : '' ?>" id="yeniTakimPaneli">
        <div class="studio-drawer">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h6 class="fw-bold mb-0"><i class="bi bi-shield-plus me-2 text-primary"></i>Yeni Kulüp Kaydı</h6>
                <button type="button" class="btn-close small" data-bs-toggle="collapse" data-bs-target="#yeniTakimPaneli"></button>
            </div>
            <form method="POST" class="row g-3 align-items-end">
                <input type="hidden" name="islem" value="takim_ekle">
                <?php foreach ($takimMeta['sutunlar'] as $sutun):
                    if ($sutun['column_name'] === $takimMeta['pk']) continue;
                    formAlaniCiz($sutun, $takimMeta, $takimlar, $stadyumHaritasi);
                endforeach; ?>
                <div class="col-md-3 text-md-end">
                    <button type="submit" class="btn btn-primary w-100">
                        <i class="bi bi-check2 me-1"></i> Kulübü Kaydet
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- ÇEKMECE 2: KULÜP GÜNCELLE -->
    <div class="collapse" id="duzenleTakimPaneli">
        <div class="studio-drawer" style="border-left: 4px solid #2d6a4f;">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h6 class="fw-bold mb-0"><i class="bi bi-pencil-square me-2 text-primary"></i>Kulüp Bilgilerini Güncelle</h6>
                <button type="button" class="btn-close small" data-bs-toggle="collapse" data-bs-target="#duzenleTakimPaneli"></button>
            </div>
            <form method="POST" class="row g-3 align-items-end">
                <input type="hidden" name="islem" value="takim_guncelle">
                <input type="hidden" name="kayit_id" id="edit_takim_id">
                <?php foreach ($takimMeta['sutunlar'] as $sutun):
                    if ($sutun['column_name'] === $takimMeta['pk']) continue;
                    formAlaniCiz($sutun, $takimMeta, $takimlar, $stadyumHaritasi, 'edit_takim_');
                endforeach; ?>
                <div class="col-md-3 text-md-end">
                    <button type="submit" class="btn btn-primary w-100">
                        <i class="bi bi-check2-all me-1"></i> Değişiklikleri Kaydet
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- ÇEKMECE 3: YENİ FUTBOLCU EKLE -->
    <div class="collapse <?= $aktifDrawer === 'yeniOyuncuPaneli' ? 'show' : '' ?>" id="yeniOyuncuPaneli">
        <div class="studio-drawer">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h6 class="fw-bold mb-0"><i class="bi bi-person-plus-fill me-2 text-primary"></i>Yeni Futbolcu Lisans Kaydı</h6>
                <button type="button" class="btn-close small" data-bs-toggle="collapse" data-bs-target="#yeniOyuncuPaneli"></button>
            </div>
            <form method="POST" class="row g-3 align-items-end">
                <input type="hidden" name="islem" value="oyuncu_ekle">

                <?php if ($statuSecimiVarMi): ?>
                    <div class="col-md-3">
                        <label class="form-label">Lisans Statüsü (Prof / Amatör)</label>
                        <select name="oyuncu_statu" id="yeniOyuncuStatu" class="form-select" onchange="statuAlanlariDegisti()">
                            <?php if ($proMeta || $turKolonu): ?><option value="profesyonel">Profesyonel Futbolcu</option><?php endif; ?>
                            <?php if ($amatorMeta || $turKolonu): ?><option value="amator">Amatör Futbolcu</option><?php endif; ?>
                            <option value="genel">Standart Kayıt</option>
                        </select>
                    </div>
                <?php endif; ?>

                <?php foreach ($oyuncuMeta['sutunlar'] as $sutun):
                    if ($sutun['column_name'] === $oyuncuMeta['pk']) continue;
                    formAlaniCiz($sutun, $oyuncuMeta, $takimlar, $stadyumHaritasi);
                endforeach; ?>

                <?php foreach ($proEkSutunlar as $sutun):
                    formAlaniCiz($sutun, $proMeta, $takimlar, $stadyumHaritasi, '', 'statu-alan statu-profesyonel');
                endforeach; ?>

                <?php foreach ($amatorEkSutunlar as $sutun):
                    formAlaniCiz($sutun, $amatorMeta, $takimlar, $stadyumHaritasi, '', 'statu-alan statu-amator');
                endforeach; ?>

                <div class="col-md-3 text-md-end">
                    <button type="submit" class="btn btn-primary w-100">
                        <i class="bi bi-check2 me-1"></i> Futbolcuyu Kaydet
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- ÇEKMECE 4: FUTBOLCU GÜNCELLE -->
    <div class="collapse" id="duzenleOyuncuPaneli">
        <div class="studio-drawer" style="border-left: 4px solid #2d6a4f;">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h6 class="fw-bold mb-0"><i class="bi bi-pencil-square me-2 text-primary"></i>Futbolcu Bilgilerini &amp; Lisans Statüsünü Güncelle</h6>
                <button type="button" class="btn-close small" data-bs-toggle="collapse" data-bs-target="#duzenleOyuncuPaneli"></button>
            </div>
            <form method="POST" class="row g-3 align-items-end">
                <input type="hidden" name="islem" value="oyuncu_guncelle">
                <input type="hidden" name="kayit_id" id="edit_oyuncu_id">
                <input type="hidden" name="eski_statu" id="edit_oyuncu_eski_statu">

                <?php if ($statuSecimiVarMi): ?>
                    <div class="col-md-3">
                        <label class="form-label">Lisans Statüsü (Prof / Amatör)</label>
                        <select name="oyuncu_statu" id="edit_oyuncu_statu" class="form-select" onchange="editStatuAlanlariDegisti()">
                            <?php if ($proMeta || $turKolonu): ?><option value="profesyonel">Profesyonel Futbolcu</option><?php endif; ?>
                            <?php if ($amatorMeta || $turKolonu): ?><option value="amator">Amatör Futbolcu</option><?php endif; ?>
                            <option value="genel">Standart Kayıt</option>
                        </select>
                    </div>
                <?php endif; ?>

                <?php foreach ($oyuncuMeta['sutunlar'] as $sutun):
                    if ($sutun['column_name'] === $oyuncuMeta['pk']) continue;
                    formAlaniCiz($sutun, $oyuncuMeta, $takimlar, $stadyumHaritasi, 'edit_oyuncu_');
                endforeach; ?>

                <?php foreach ($proEkSutunlar as $sutun):
                    formAlaniCiz($sutun, $proMeta, $takimlar, $stadyumHaritasi, 'edit_oyuncu_', 'edit-statu edit-statu-profesyonel');
                endforeach; ?>

                <?php foreach ($amatorEkSutunlar as $sutun):
                    formAlaniCiz($sutun, $amatorMeta, $takimlar, $stadyumHaritasi, 'edit_oyuncu_', 'edit-statu edit-statu-amator');
                endforeach; ?>

                <div class="col-md-3 text-md-end">
                    <button type="submit" class="btn btn-primary w-100">
                        <i class="bi bi-check2-all me-1"></i> Değişiklikleri Kaydet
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
                    <div class="bento-stat-label">Kayıtlı Kulüp</div>
                    <div class="bento-stat-value">
                        <?= count($takimlar) ?>
                        <span class="fs-6 fw-normal text-muted">(<?= $aktifTakimSayisi ?> Aktif)</span>
                    </div>
                </div>
                <div class="bento-icon-box bento-icon-sage">
                    <i class="bi bi-shield-fill-check"></i>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="bento-stat">
                <div>
                    <div class="bento-stat-label">Toplam Futbolcu</div>
                    <div class="bento-stat-value"><?= count($oyuncular) ?></div>
                </div>
                <div class="bento-icon-box bento-icon-blush">
                    <i class="bi bi-people-fill"></i>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="bento-stat">
                <div>
                    <div class="bento-stat-label">Lisans Dağılımı</div>
                    <div class="bento-stat-value" style="font-size: 1.25rem;">
                        <?= $proSayisi ?> Pro <span class="text-muted fw-normal">•</span> <?= $amatorSayisi ?> Amatör
                    </div>
                </div>
                <div class="bento-icon-box bento-icon-sage">
                    <i class="bi bi-person-vcard-fill"></i>
                </div>
            </div>
        </div>
    </div>

    <!-- 1. BÖLÜM: KULÜPLER VİTRİNİ -->
    <div class="d-flex justify-content-between align-items-center mb-3 mt-4">
        <h5 class="fw-bold mb-0" style="font-family: 'Outfit', sans-serif; font-size: 1.35rem;">
            <i class="bi bi-shield me-2 text-primary"></i>Lig Kulüpleri
        </h5>
        <span class="badge bg-primary"><?= count($takimlar) ?> Kulüp</span>
    </div>

    <div class="row g-3 mb-5">
        <?php foreach ($takimlar as $t):
            $tId = (int)$t['takim_no'];
            $aktif = ($t['aktif_mi'] ?? true) === true || ($t['aktif_mi'] ?? '') === 't';
            $stadAd = (!empty($t['stadyum_no']) && isset($stadyumHaritasi[(int)$t['stadyum_no']]))
                ? $stadyumHaritasi[(int)$t['stadyum_no']]
                : 'Stadyum Atanmadı';
            $kadroSayi = $kadroSayilari[$tId] ?? 0;
        ?>
            <div class="col-md-6 col-lg-4">
                <div class="match-card h-100 d-flex flex-column justify-content-between" style="<?= !$aktif ? 'opacity: 0.72;' : '' ?>">
                    <div>
                        <div class="d-flex justify-content-between align-items-start mb-3">
                            <div class="d-flex align-items-center gap-2">
                                <span class="team-monogram m-0"><?= h(takimKisaltma($t['adi'])) ?></span>
                                <div>
                                    <div class="fw-bold" style="font-family: 'Outfit', sans-serif; font-size: 1.05rem;">
                                        <?= h($t['adi']) ?>
                                    </div>
                                    <div class="text-muted" style="font-size: 0.74rem;">
                                        <?= h($t['sehir'] ?? '-') ?>
                                        <?php if (!empty($t['kurulus_yili'])): ?> • <?= h($t['kurulus_yili']) ?><?php endif; ?>
                                    </div>
                                </div>
                            </div>
                            <span class="badge <?= $aktif ? 'bg-primary' : 'bg-secondary' ?>">
                                <?= $aktif ? 'Aktif' : 'Pasif' ?>
                            </span>
                        </div>

                        <div class="small text-muted mb-3">
                            <div><i class="bi bi-geo-alt me-1"></i><?= h($stadAd) ?></div>
                            <?php if (!empty($t['baskan'])): ?>
                                <div><i class="bi bi-person-tie me-1"></i>Başkan: <?= h($t['baskan']) ?></div>
                            <?php endif; ?>
                        </div>
                    </div>

                    <div class="d-flex justify-content-between align-items-center pt-2 border-top" style="border-color: #edf2ef !important;">
                        <span class="score-pill" style="padding: 0.2rem 0.6rem; font-size: 0.78rem;">
                            <?= $kadroSayi ?> Futbolcu
                        </span>
                        <div class="d-flex gap-1">
                            <button type="button"
                                    class="btn btn-soft btn-sm"
                                    onclick='StudioEditor.ac("duzenleTakimPaneli", <?= json_encode($t, JSON_UNESCAPED_UNICODE) ?>, "edit_takim_", "edit_takim_id", <?= $tId ?>)'>
                                <i class="bi bi-pencil-square me-1"></i>Düzenle
                            </button>
                            <form method="POST" class="d-inline" onsubmit="return confirm('Bu kulübü silmek istediğine emin misin?');">
                                <input type="hidden" name="islem" value="takim_sil">
                                <input type="hidden" name="kayit_id" value="<?= $tId ?>">
                                <button type="submit" class="btn btn-outline-danger btn-sm"><i class="bi bi-trash3"></i></button>
                            </form>
                        </div>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>

    <!-- 2. BÖLÜM: FUTBOLCU KADRO LİSTESİ (STATÜ FİLTRESİ + JS CANLI ARAMA + GÜNCELLEME) -->
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <div class="d-flex flex-wrap align-items-center gap-2">
            <h5 class="fw-bold mb-0" style="font-family: 'Outfit', sans-serif; font-size: 1.35rem;">
                <i class="bi bi-people me-2 text-primary"></i>Futbolcu Kadrosu
            </h5>
            <span id="oyuncuCanliSayac" class="badge bg-primary"><?= count($oyuncular) ?> Kayıt</span>

            <div class="btn-group btn-group-sm ms-2" role="group">
                <button type="button" class="btn btn-primary statu-filtre-btn" data-filtre="tumu" onclick="statuFiltrele(this)">Tümü</button>
                <button type="button" class="btn btn-outline-secondary statu-filtre-btn" data-filtre="profesyonel" onclick="statuFiltrele(this)">Profesyonel (<?= $proSayisi ?>)</button>
                <button type="button" class="btn btn-outline-secondary statu-filtre-btn" data-filtre="amator" onclick="statuFiltrele(this)">Amatör (<?= $amatorSayisi ?>)</button>
            </div>
        </div>

        <div class="input-group input-group-sm" style="max-width: 300px;">
            <span class="input-group-text bg-white"><i class="bi bi-search text-muted"></i></span>
            <input type="text"
                   id="oyuncuAramaInput"
                   class="form-control"
                   placeholder="Futbolcu, kulüp veya mevki ara..."
                   data-live-search
                   data-target="#oyuncuTabloGovde"
                   data-count-target="#oyuncuCanliSayac">
        </div>
    </div>

    <div class="card">
        <div class="table-responsive">
            <table class="table table-hover align-middle">
                <thead class="table-dark">
                    <tr>
                        <th>Futbolcu</th>
                        <th>Kulüp</th>
                        <th>Mevki</th>
                        <th>Lisans Statüsü</th>
                        <th class="text-end">İşlem</th>
                    </tr>
                </thead>
                <tbody id="oyuncuTabloGovde">
                    <?php if (empty($oyuncular)): ?>
                        <tr>
                            <td colspan="5" class="text-center text-muted py-4 small">
                                Kayıtlı futbolcu bulunmuyor.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($oyuncular as $o):
                            $oId = (int)$o[$oyuncuMeta['pk']];
                            $tamAd = trim(($o[$adKolonu] ?? '') . ' ' . ($o[$soyadKolonu] ?? ''));
                            $forma = $formaKolonu ? ($o[$formaKolonu] ?? '-') : '-';
                            $mevki = $mevkiKolonu ? ($o[$mevkiKolonu] ?? '-') : '-';
                            $kulupAd = $o['takim_adi'] ?? 'Kulüpsüz';
                            $statuKod = $o['_resolved_statu'] ?? 'genel';

                            $statuEtiket = 'Standart';
                            $statuRenk = 'bg-secondary';
                            if ($statuKod === 'profesyonel') {
                                $statuEtiket = 'Profesyonel';
                                $statuRenk = 'bg-primary';
                            } elseif ($statuKod === 'amator') {
                                $statuEtiket = 'Amatör';
                                $statuRenk = 'bg-info text-dark';
                            }
                        ?>
                            <tr data-search-item data-statu="<?= h($statuKod) ?>">
                                <td>
                                    <div class="d-flex align-items-center gap-2">
                                        <span class="score-pill" style="padding: 0.2rem 0.55rem; font-size: 0.78rem;">
                                            #<?= h($forma) ?>
                                        </span>
                                        <div>
                                            <div class="fw-bold"><?= h($tamAd) ?></div>
                                            <?php if (!empty($o['uyruk'])): ?>
                                                <div class="text-muted" style="font-size: 0.72rem;"><?= h($o['uyruk']) ?></div>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </td>
                                <td>
                                    <span class="fw-semibold"><?= h($kulupAd) ?></span>
                                </td>
                                <td><?= h($mevki) ?></td>
                                <td>
                                    <span class="badge <?= $statuRenk ?>"><?= $statuEtiket ?></span>
                                </td>
                                <td class="text-end text-nowrap">
                                    <button type="button"
                                            class="btn btn-soft btn-sm me-1"
                                            data-kayit="<?= h(json_encode($o, JSON_UNESCAPED_UNICODE)) ?>"
                                            onclick="oyuncuDuzenleAc(this)">
                                        <i class="bi bi-pencil-square me-1"></i>Düzenle
                                    </button>
                                    <form method="POST" class="d-inline" onsubmit="return confirm('Bu futbolcuyu silmek istediğine emin misin?');">
                                        <input type="hidden" name="islem" value="oyuncu_sil">
                                        <input type="hidden" name="kayit_id" value="<?= $oId ?>">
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

<footer class="designer-footer">
    Sima Nur Güler • Veritabanı Yönetim Sistemleri Projesi
</footer>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="app.js"></script>
<script>
const oyuncuPkKolon = <?= json_encode($oyuncuMeta['pk']) ?>;

function alanGorunurluguVeZorunluluk(kapsayici, goster) {
    kapsayici.style.display = goster ? '' : 'none';
    kapsayici.querySelectorAll('input, select, textarea').forEach((input) => {
        if (input.dataset.wasRequired === '1') {
            input.required = goster;
        }
    });
}

function statuAlanlariDegisti() {
    const secim = document.getElementById('yeniOyuncuStatu');
    if (!secim) return;
    document.querySelectorAll('.statu-alan').forEach((el) => {
        alanGorunurluguVeZorunluluk(el, el.classList.contains('statu-' + secim.value));
    });
}

function editStatuAlanlariDegisti() {
    const secim = document.getElementById('edit_oyuncu_statu');
    if (!secim) return;
    document.querySelectorAll('.edit-statu').forEach((el) => {
        alanGorunurluguVeZorunluluk(el, el.classList.contains('edit-statu-' + secim.value));
    });
}

function oyuncuDuzenleAc(btn) {
    const veri = JSON.parse(btn.dataset.kayit);
    const statu = veri._resolved_statu || 'genel';

    const eskiEl = document.getElementById('edit_oyuncu_eski_statu');
    if (eskiEl) eskiEl.value = statu;

    const statuSelect = document.getElementById('edit_oyuncu_statu');
    if (statuSelect) {
        statuSelect.value = statu;
        editStatuAlanlariDegisti();
    }

    StudioEditor.ac('duzenleOyuncuPaneli', veri, 'edit_oyuncu_', 'edit_oyuncu_id', veri[oyuncuPkKolon]);
}

function statuFiltrele(btn) {
    document.querySelectorAll('.statu-filtre-btn').forEach((b) => {
        b.classList.remove('btn-primary');
        b.classList.add('btn-outline-secondary');
    });
    btn.classList.remove('btn-outline-secondary');
    btn.classList.add('btn-primary');

    const seciliFiltre = btn.dataset.filtre;
    const satirlar = document.querySelectorAll('#oyuncuTabloGovde tr[data-search-item]');
    let gorunen = 0;

    satirlar.forEach((tr) => {
        const eslesti = (seciliFiltre === 'tumu' || tr.dataset.statu === seciliFiltre);
        tr.style.display = eslesti ? '' : 'none';
        if (eslesti) gorunen++;
    });

    const sayac = document.getElementById('oyuncuCanliSayac');
    if (sayac) sayac.textContent = gorunen + ' Kayıt';
}

document.addEventListener('DOMContentLoaded', () => {
    statuAlanlariDegisti();
    editStatuAlanlariDegisti();
});
</script>
</body>
</html>