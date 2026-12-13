-- ==========================================
-- 1. FONKSİYONLAR VE SAKLI YORDAMLAR
-- ==========================================

CREATE FUNCTION public.fn_kirmizi_kart_ceza_ekle() RETURNS trigger
    LANGUAGE plpgsql
    AS $$
BEGIN
    INSERT INTO "Cezalar" (
        oyuncu_no,
        mac_no,
        ceza_turu,
        dakika,
        aciklama,
        kac_mac_men_cezasi
    )
    VALUES (
        NEW.oyuncu_no,
        NEW.mac_no,
        'Kırmızı Kart',
        90,
        'Maç istatistiklerinde kırmızı kart görüldüğü için otomatik oluşturulan disiplin cezası.',
        1
    );

    RETURN NEW;
END;
$$;

CREATE FUNCTION public.fn_mac_durum_senkronize() RETURNS trigger
    LANGUAGE plpgsql
    AS $$
BEGIN
    IF NEW.ev_sahibi_skor IS NOT NULL AND NEW.deplasman_takim_skor IS NOT NULL THEN
        NEW.durum := TRUE;
    ELSE
        NEW.durum := FALSE;
    END IF;
    RETURN NEW;
END;
$$;

CREATE FUNCTION public.fn_mac_takim_kontrol() RETURNS trigger
    LANGUAGE plpgsql
    AS $$
DECLARE
    v_ev_aktif BOOLEAN;
    v_dep_aktif BOOLEAN;
    v_ev_adi VARCHAR;
    v_dep_adi VARCHAR;
BEGIN
    -- 1. Aynı takımın kendisiyle maç yapmasını engelle
    IF NEW.ev_sahibi_no = NEW.deplasman_no THEN
        RAISE EXCEPTION 'Hata: Ev sahibi ve deplasman takımı aynı olamaz!';
    END IF;

    -- 2. Ev sahibi takımın aktiflik durumunu kontrol et
    SELECT aktif_mi, adi INTO v_ev_aktif, v_ev_adi
    FROM "Takimlar"
    WHERE takim_no = NEW.ev_sahibi_no;

    IF v_ev_aktif = FALSE THEN
        RAISE EXCEPTION 'Hata: Ev sahibi takım (%) pasif durumda olduğu için fikstüre eklenemez!', v_ev_adi;
    END IF;

    -- 3. Deplasman takımının aktiflik durumunu kontrol et
    SELECT aktif_mi, adi INTO v_dep_aktif, v_dep_adi
    FROM "Takimlar"
    WHERE takim_no = NEW.deplasman_no;

    IF v_dep_aktif = FALSE THEN
        RAISE EXCEPTION 'Hata: Deplasman takımı (%) pasif durumda olduğu için fikstüre eklenemez!', v_dep_adi;
    END IF;

    RETURN NEW;
END;
$$;

CREATE FUNCTION public.fn_oyuncu_mac_takim_kontrol() RETURNS trigger
    LANGUAGE plpgsql
    AS $$
DECLARE
    v_oyuncu_takim_no INTEGER;
    v_takim_adi       VARCHAR;
    v_ev_sahibi_no    INTEGER;
    v_deplasman_no    INTEGER;
BEGIN
    SELECT o.takim_no, t.adi
    INTO v_oyuncu_takim_no, v_takim_adi
    FROM "Oyuncular" o
    JOIN "Takimlar" t ON o.takim_no = t.takim_no
    WHERE o.oyuncu_no = NEW.oyuncu_no;

    SELECT ev_sahibi_no, deplasman_no
    INTO v_ev_sahibi_no, v_deplasman_no
    FROM "Maclar"
    WHERE mac_no = NEW.mac_no;

    IF v_oyuncu_takim_no IS DISTINCT FROM v_ev_sahibi_no
       AND v_oyuncu_takim_no IS DISTINCT FROM v_deplasman_no THEN
        RAISE EXCEPTION 'İş Kuralı İhlali: Bu futbolcunun takımı (%) seçilen karşılaşmada yer almadığı için maç istatistiği veya gol girilemez!',
            COALESCE(v_takim_adi, 'Bilinmiyor');
    END IF;

    RETURN NEW;
END;
$$;

CREATE FUNCTION public.fn_puan_durumu_guncelle() RETURNS trigger
    LANGUAGE plpgsql
    AS $$
DECLARE
    v_ev_puan INTEGER := 0;
    v_dep_puan INTEGER := 0;
    v_ev_galibiyet INTEGER := 0;
    v_dep_galibiyet INTEGER := 0;
    v_beraberlik INTEGER := 0;
    v_ev_maglubiyet INTEGER := 0;
    v_dep_maglubiyet INTEGER := 0;
BEGIN
    -- Maç daha önce oynanmışsa (OLD.durum = TRUE), eski skorun puan tablosuna etkisini geri al
    IF TG_OP = 'UPDATE' AND OLD.durum = TRUE AND OLD.ev_sahibi_skor IS NOT NULL AND OLD.deplasman_takim_skor IS NOT NULL THEN
        IF OLD.ev_sahibi_skor > OLD.deplasman_takim_skor THEN
            v_ev_puan := 3; v_ev_galibiyet := 1; v_dep_maglubiyet := 1;
        ELSIF OLD.ev_sahibi_skor < OLD.deplasman_takim_skor THEN
            v_dep_puan := 3; v_dep_galibiyet := 1; v_ev_maglubiyet := 1;
        ELSE
            v_ev_puan := 1; v_dep_puan := 1; v_beraberlik := 1;
        END IF;

        UPDATE "Puan_Durumu"
        SET oynanan_mac = GREATEST(0, oynanan_mac - 1),
            galibiyet = GREATEST(0, galibiyet - v_ev_galibiyet),
            beraberlik = GREATEST(0, beraberlik - v_beraberlik),
            maglubiyet = GREATEST(0, maglubiyet - v_ev_maglubiyet),
            atilan_gol_sayisi = GREATEST(0, atilan_gol_sayisi - OLD.ev_sahibi_skor),
            yenilen_gol_sayisi = GREATEST(0, yenilen_gol_sayisi - OLD.deplasman_takim_skor),
            averaj = averaj - (OLD.ev_sahibi_skor - OLD.deplasman_takim_skor),
            toplam_puan = GREATEST(0, toplam_puan - v_ev_puan)
        WHERE sezon_no = OLD.sezon_no AND takim_no = OLD.ev_sahibi_no;

        UPDATE "Puan_Durumu"
        SET oynanan_mac = GREATEST(0, oynanan_mac - 1),
            galibiyet = GREATEST(0, galibiyet - v_dep_galibiyet),
            beraberlik = GREATEST(0, beraberlik - v_beraberlik),
            maglubiyet = GREATEST(0, maglubiyet - v_dep_maglubiyet),
            atilan_gol_sayisi = GREATEST(0, atilan_gol_sayisi - OLD.deplasman_takim_skor),
            yenilen_gol_sayisi = GREATEST(0, yenilen_gol_sayisi - OLD.ev_sahibi_skor),
            averaj = averaj - (OLD.deplasman_takim_skor - OLD.ev_sahibi_skor),
            toplam_puan = GREATEST(0, toplam_puan - v_dep_puan)
        WHERE sezon_no = OLD.sezon_no AND takim_no = OLD.deplasman_no;
    END IF;

    -- Yeni skor geçerliyse (NEW.durum = TRUE), yeni istatistikleri puan tablosuna işle
    IF NEW.durum = TRUE AND NEW.ev_sahibi_skor IS NOT NULL AND NEW.deplasman_takim_skor IS NOT NULL THEN
        v_ev_puan := 0; v_dep_puan := 0;
        v_ev_galibiyet := 0; v_dep_galibiyet := 0;
        v_beraberlik := 0;
        v_ev_maglubiyet := 0; v_dep_maglubiyet := 0;

        IF NEW.ev_sahibi_skor > NEW.deplasman_takim_skor THEN
            v_ev_puan := 3; v_ev_galibiyet := 1; v_dep_maglubiyet := 1;
        ELSIF NEW.ev_sahibi_skor < NEW.deplasman_takim_skor THEN
            v_dep_puan := 3; v_dep_galibiyet := 1; v_ev_maglubiyet := 1;
        ELSE
            v_ev_puan := 1; v_dep_puan := 1; v_beraberlik := 1;
        END IF;

        INSERT INTO "Puan_Durumu" (sezon_no, takim_no, lig_no, oynanan_mac, galibiyet, beraberlik, maglubiyet, atilan_gol_sayisi, yenilen_gol_sayisi, averaj, toplam_puan)
        VALUES (NEW.sezon_no, NEW.ev_sahibi_no, NEW.lig_no, 0, 0, 0, 0, 0, 0, 0, 0)
        ON CONFLICT (sezon_no, takim_no) DO NOTHING;

        INSERT INTO "Puan_Durumu" (sezon_no, takim_no, lig_no, oynanan_mac, galibiyet, beraberlik, maglubiyet, atilan_gol_sayisi, yenilen_gol_sayisi, averaj, toplam_puan)
        VALUES (NEW.sezon_no, NEW.deplasman_no, NEW.lig_no, 0, 0, 0, 0, 0, 0, 0, 0)
        ON CONFLICT (sezon_no, takim_no) DO NOTHING;

        UPDATE "Puan_Durumu"
        SET oynanan_mac = oynanan_mac + 1,
            galibiyet = galibiyet + v_ev_galibiyet,
            beraberlik = beraberlik + v_beraberlik,
            maglubiyet = maglubiyet + v_ev_maglubiyet,
            atilan_gol_sayisi = atilan_gol_sayisi + NEW.ev_sahibi_skor,
            yenilen_gol_sayisi = yenilen_gol_sayisi + NEW.deplasman_takim_skor,
            averaj = averaj + (NEW.ev_sahibi_skor - NEW.deplasman_takim_skor),
            toplam_puan = toplam_puan + v_ev_puan
        WHERE sezon_no = NEW.sezon_no AND takim_no = NEW.ev_sahibi_no;

        UPDATE "Puan_Durumu"
        SET oynanan_mac = oynanan_mac + 1,
            galibiyet = galibiyet + v_dep_galibiyet,
            beraberlik = beraberlik + v_beraberlik,
            maglubiyet = maglubiyet + v_dep_maglubiyet,
            atilan_gol_sayisi = atilan_gol_sayisi + NEW.deplasman_takim_skor,
            yenilen_gol_sayisi = yenilen_gol_sayisi + NEW.ev_sahibi_skor,
            averaj = averaj + (NEW.deplasman_takim_skor - NEW.ev_sahibi_skor),
            toplam_puan = toplam_puan + v_dep_puan
        WHERE sezon_no = NEW.sezon_no AND takim_no = NEW.deplasman_no;
    END IF;

    RETURN NEW;
END;
$$;

CREATE FUNCTION public.fn_puan_durumu_oto() RETURNS trigger
    LANGUAGE plpgsql
    AS $$
BEGIN
    IF NEW.puan_no IS NULL THEN
        NEW.puan_no := nextval('puan_durumu_puan_no_seq');
    END IF;

    IF NEW.sezon_no IS NULL THEN
        SELECT sezon_no INTO NEW.sezon_no
        FROM "Sezonlar"
        ORDER BY sezon_no DESC
        LIMIT 1;
    END IF;

    IF NEW.lig_no IS NULL THEN
        SELECT lig_no INTO NEW.lig_no
        FROM "Maclar"
        WHERE (ev_sahibi_no = NEW.takim_no OR deplasman_no = NEW.takim_no)
          AND sezon_no = NEW.sezon_no
          AND lig_no IS NOT NULL
        ORDER BY mac_no DESC
        LIMIT 1;

        IF NEW.lig_no IS NULL THEN
            SELECT lig_no INTO NEW.lig_no
            FROM "Ligler"
            ORDER BY lig_no
            LIMIT 1;
        END IF;
    END IF;

    RETURN NEW;
END;
$$;

CREATE FUNCTION public.fn_puan_no_oto() RETURNS trigger
    LANGUAGE plpgsql
    AS $$
BEGIN
    IF NEW.puan_no IS NULL THEN
        NEW.puan_no := nextval('puan_durumu_puan_no_seq');
    END IF;
    RETURN NEW;
END;
$$;

CREATE FUNCTION public.fn_sakat_oyuncu_istatistik_engelle() RETURNS trigger
    LANGUAGE plpgsql
    AS $$
DECLARE
    v_mac_tarihi   DATE;
    v_sakatlik_adi TEXT;
BEGIN
    SELECT COALESCE(
        NULLIF(to_jsonb(m)->>'tarih', '')::date,
        NULLIF(to_jsonb(m)->>'mac_tarihi', '')::date
    )
    INTO v_mac_tarihi
    FROM "Maclar" m
    WHERE m.mac_no = NEW.mac_no;

    SELECT s.sakatlik_turu
    INTO v_sakatlik_adi
    FROM "Sakatliklar" s
    WHERE s.oyuncu_no = NEW.oyuncu_no
      AND (
          (
              v_mac_tarihi IS NOT NULL
              AND s.baslangic_tarihi <= v_mac_tarihi
              AND (s.bitis_tarihi IS NULL OR s.bitis_tarihi >= v_mac_tarihi)
          )
          OR (
              v_mac_tarihi IS NULL
              AND (s.bitis_tarihi IS NULL OR s.bitis_tarihi >= CURRENT_DATE)
          )
      )
    LIMIT 1;

    IF FOUND THEN
        RAISE EXCEPTION 'İş Kuralı İhlali: Bu futbolcunun aktif sakatlığı (%) bulunduğu için maç istatistiği veya gol girilemez!',
            COALESCE(v_sakatlik_adi, 'Belirtilmemiş');
    END IF;

    RETURN NEW;
END;
$$;

CREATE FUNCTION public.fn_sakat_oyuncu_kontrol() RETURNS trigger
    LANGUAGE plpgsql
    AS $$
DECLARE
    v_mac_tarihi DATE;
    v_sakatlik_turu VARCHAR;
BEGIN
    SELECT mac_tarihi INTO v_mac_tarihi
    FROM "Maclar"
    WHERE mac_no = NEW.mac_no;

    SELECT sakatlik_turu INTO v_sakatlik_turu
    FROM "Sakatliklar"
    WHERE oyuncu_no = NEW.oyuncu_no
      AND baslangic_tarihi <= v_mac_tarihi
      AND (bitis_tarihi IS NULL OR bitis_tarihi >= v_mac_tarihi)
    LIMIT 1;

    IF FOUND THEN
        RAISE EXCEPTION 'Hata: % numaralı oyuncu (%) sakatlığı devam ettiği için bu maçta oynatılamaz!', NEW.oyuncu_no, v_sakatlik_turu;
    END IF;

    RETURN NEW;
END;
$$;

CREATE FUNCTION public.fn_yeni_takim_puan_durumu() RETURNS trigger
    LANGUAGE plpgsql
    AS $$
DECLARE
    v_sezon_no   INTEGER;
    v_lig_no     INTEGER;
    v_has_serial BOOLEAN;
    v_next_puan  INTEGER;
BEGIN
    SELECT sezon_no INTO v_sezon_no FROM "Puan_Durumu" ORDER BY sezon_no DESC LIMIT 1;
    IF v_sezon_no IS NULL THEN
        SELECT sezon_no INTO v_sezon_no FROM "Sezonlar" ORDER BY sezon_no DESC LIMIT 1;
    END IF;
    v_sezon_no := COALESCE(v_sezon_no, 1);

    v_lig_no := COALESCE(
        NULLIF(to_jsonb(NEW)->>'lig_no', '')::integer,
        (SELECT lig_no FROM "Puan_Durumu" WHERE sezon_no = v_sezon_no AND lig_no IS NOT NULL LIMIT 1),
        (SELECT lig_no FROM "Ligler" ORDER BY lig_no ASC LIMIT 1)
    );

    SELECT (column_default IS NOT NULL OR is_identity = 'YES')
    INTO v_has_serial
    FROM information_schema.columns
    WHERE table_schema = 'public' AND table_name = 'Puan_Durumu' AND column_name = 'puan_no';

    IF COALESCE(v_has_serial, FALSE) THEN
        INSERT INTO "Puan_Durumu" (
            sezon_no, takim_no, lig_no, oynanan_mac, galibiyet, beraberlik,
            maglubiyet, atilan_gol_sayisi, yenilen_gol_sayisi, averaj, toplam_puan
        )
        VALUES (v_sezon_no, NEW.takim_no, v_lig_no, 0, 0, 0, 0, 0, 0, 0, 0)
        ON CONFLICT (sezon_no, takim_no) DO NOTHING;
    ELSE
        SELECT COALESCE(MAX(puan_no), 0) + 1 INTO v_next_puan FROM "Puan_Durumu";
        INSERT INTO "Puan_Durumu" (
            puan_no, sezon_no, takim_no, lig_no, oynanan_mac, galibiyet, beraberlik,
            maglubiyet, atilan_gol_sayisi, yenilen_gol_sayisi, averaj, toplam_puan
        )
        VALUES (v_next_puan, v_sezon_no, NEW.takim_no, v_lig_no, 0, 0, 0, 0, 0, 0, 0, 0)
        ON CONFLICT (sezon_no, takim_no) DO NOTHING;
    END IF;

    RETURN NEW;
END;
$$;

CREATE PROCEDURE public.mac_sonucu_gir(IN p_mac_no integer, IN p_ev_skor integer, IN p_dep_skor integer)
    LANGUAGE plpgsql
    AS $$
DECLARE
    v_durum BOOLEAN;
BEGIN
    SELECT durum INTO v_durum
    FROM "Maclar"
    WHERE mac_no = p_mac_no;

    IF NOT FOUND THEN
        RAISE EXCEPTION 'Hata: % numaralı maç fikstürde bulunamadı!', p_mac_no;
    END IF;

    IF v_durum = TRUE THEN
        RAISE EXCEPTION 'Hata: % numaralı maçın sonucu daha önce zaten girilmiş!', p_mac_no;
    END IF;

    IF p_ev_skor < 0 OR p_dep_skor < 0 THEN
        RAISE EXCEPTION 'Hata: Maç skorları 0''dan küçük olamaz!';
    END IF;

    UPDATE "Maclar"
    SET ev_sahibi_skor = p_ev_skor,
        deplasman_takim_skor = p_dep_skor,
        durum = TRUE
    WHERE mac_no = p_mac_no;
END;
$$;

CREATE FUNCTION public.oyuncu_performans_ozeti_getir(p_oyuncu_no integer, p_sezon_no integer) RETURNS TABLE(oyuncu_ad_soyad character varying, takim_adi character varying, mac_sayisi bigint, toplam_gol bigint, toplam_asist bigint, toplam_sari_kart bigint, toplam_kirmizi_kart bigint)
    LANGUAGE plpgsql
    AS $$
BEGIN
    RETURN QUERY
    SELECT 
        (o.adi || ' ' || o.soyadi)::VARCHAR AS oyuncu_ad_soyad,
        COALESCE(t.adi, 'Kulüpsüz')::VARCHAR AS takim_adi,
        COUNT(m.mac_no) AS mac_sayisi,
        COALESCE(SUM(i.gol_sayisi), 0) AS toplam_gol,
        COALESCE(SUM(i.asist_sayisi), 0) AS toplam_asist,
        COALESCE(SUM(i.sari_kart_sayisi), 0) AS toplam_sari_kart,
        COALESCE(SUM(i.kirmizi_kart_sayisi), 0) AS toplam_kirmizi_kart
    FROM "Oyuncular" o
    LEFT JOIN "Takimlar" t ON o.takim_no = t.takim_no
    LEFT JOIN (
        "Istatistikler" i
        INNER JOIN "Maclar" m ON i.mac_no = m.mac_no AND m.sezon_no = p_sezon_no
    ) ON o.oyuncu_no = i.oyuncu_no
    WHERE o.oyuncu_no = p_oyuncu_no
    GROUP BY o.oyuncu_no, o.adi, o.soyadi, t.adi;
END;
$$;

CREATE FUNCTION public.sezon_puan_durumu_getir(p_sezon_no integer) RETURNS TABLE(sira bigint, takim_adi character varying, oynanan_mac integer, galibiyet integer, beraberlik integer, maglubiyet integer, atilan_gol integer, yenilen_gol integer, averaj integer, puan integer)
    LANGUAGE plpgsql
    AS $$
BEGIN
    RETURN QUERY
    SELECT 
        ROW_NUMBER() OVER (ORDER BY pd.toplam_puan DESC, pd.averaj DESC, pd.atilan_gol_sayisi DESC) AS sira,
        t.adi AS takim_adi,
        pd.oynanan_mac,
        pd.galibiyet,
        pd.beraberlik,
        pd.maglubiyet,
        pd.atilan_gol_sayisi AS atilan_gol,
        pd.yenilen_gol_sayisi AS yenilen_gol,
        pd.averaj,
        pd.toplam_puan AS puan
    FROM "Puan_Durumu" pd
    INNER JOIN "Takimlar" t ON pd.takim_no = t.takim_no
    WHERE pd.sezon_no = p_sezon_no
    ORDER BY pd.toplam_puan DESC, pd.averaj DESC, pd.atilan_gol_sayisi DESC;
END;
$$;

CREATE PROCEDURE public.transfer_yap(IN p_oyuncu_no integer, IN p_yeni_takim_no integer, IN p_tur character varying, IN p_bedel integer DEFAULT 0)
    LANGUAGE plpgsql
    AS $$
DECLARE
    v_eski_takim_no INTEGER;
BEGIN
    SELECT takim_no INTO v_eski_takim_no
    FROM "Oyuncular"
    WHERE oyuncu_no = p_oyuncu_no;

    IF NOT FOUND THEN
        RAISE EXCEPTION 'Hata: % numaralı oyuncu sistemde bulunamadı!', p_oyuncu_no;
    END IF;

    IF v_eski_takim_no = p_yeni_takim_no THEN
        RAISE EXCEPTION 'Hata: Oyuncu zaten bu takımda oynuyor!';
    END IF;

    INSERT INTO "Transferler" (oyuncu_no, eski_takim_no, yeni_takim_no, tarih, tur, bedel)
    VALUES (p_oyuncu_no, v_eski_takim_no, p_yeni_takim_no, CURRENT_DATE, p_tur, p_bedel);

    UPDATE "Oyuncular"
    SET takim_no = p_yeni_takim_no
    WHERE oyuncu_no = p_oyuncu_no;
END;
$$;

-- ==========================================
-- 2. TABLOLAR VE SEQUENCE TANIMLARI (DDL)
-- ==========================================

CREATE TABLE public."Amator_Oyuncular" (
    oyuncu_no integer NOT NULL,
    amator_lisans_no integer NOT NULL,
    ilk_lisans_tarihi date NOT NULL,
    veli_onay boolean NOT NULL
);

CREATE TABLE public."Antrenorler" (
    antrenor_no integer NOT NULL,
    takim_no integer,
    adi character varying NOT NULL,
    soyadi character varying NOT NULL,
    lisans_tipi character varying NOT NULL,
    sozlesme_bitis date NOT NULL
);

ALTER TABLE public."Antrenorler" ALTER COLUMN antrenor_no ADD GENERATED ALWAYS AS IDENTITY (
    SEQUENCE NAME public."Antrenorler_antrenor_no_seq"
    START WITH 1 INCREMENT BY 1 NO MINVALUE NO MAXVALUE CACHE 1
);

CREATE TABLE public."Cezalar" (
    ceza_no integer NOT NULL,
    oyuncu_no integer NOT NULL,
    mac_no integer NOT NULL,
    ceza_turu character varying NOT NULL,
    dakika integer NOT NULL,
    aciklama character varying,
    kac_mac_men_cezasi integer DEFAULT 0 NOT NULL
);

ALTER TABLE public."Cezalar" ALTER COLUMN ceza_no ADD GENERATED ALWAYS AS IDENTITY (
    SEQUENCE NAME public."Cezalar_ceza_no_seq"
    START WITH 1 INCREMENT BY 1 NO MINVALUE NO MAXVALUE CACHE 1
);

CREATE TABLE public."Hakemler" (
    hakem_no integer NOT NULL,
    adi character varying NOT NULL,
    soyadi character varying NOT NULL,
    lisans_seviyesi character varying NOT NULL
);

ALTER TABLE public."Hakemler" ALTER COLUMN hakem_no ADD GENERATED ALWAYS AS IDENTITY (
    SEQUENCE NAME public."Hakemler_hakem_no_seq"
    START WITH 1 INCREMENT BY 1 NO MINVALUE NO MAXVALUE CACHE 1
);

CREATE TABLE public."Istatistikler" (
    oyuncu_no integer NOT NULL,
    mac_no integer NOT NULL,
    gol_sayisi integer DEFAULT 0 NOT NULL,
    asist_sayisi integer DEFAULT 0 NOT NULL,
    sari_kart_sayisi integer DEFAULT 0 NOT NULL,
    kirmizi_kart_sayisi integer DEFAULT 0 NOT NULL
);

CREATE TABLE public."Ligler" (
    lig_no integer NOT NULL,
    lig_adi character varying NOT NULL,
    ulke character varying NOT NULL,
    seviye character varying NOT NULL,
    ana_sponsor character varying
);

ALTER TABLE public."Ligler" ALTER COLUMN lig_no ADD GENERATED ALWAYS AS IDENTITY (
    SEQUENCE NAME public."Ligler_lig_no_seq"
    START WITH 1 INCREMENT BY 1 NO MINVALUE NO MAXVALUE CACHE 1
);

CREATE TABLE public."Mac_Hakemleri" (
    mac_no integer NOT NULL,
    hakem_no integer NOT NULL,
    gorev_tipi character varying NOT NULL
);

CREATE TABLE public."Maclar" (
    mac_no integer NOT NULL,
    lig_no integer NOT NULL,
    ev_sahibi_no integer NOT NULL,
    deplasman_no integer NOT NULL,
    stadyum_no integer NOT NULL,
    sezon_no integer NOT NULL,
    mac_tarihi date NOT NULL,
    mac_saati time without time zone NOT NULL,
    ev_sahibi_skor integer,
    deplasman_takim_skor integer,
    durum boolean DEFAULT false NOT NULL
);

ALTER TABLE public."Maclar" ALTER COLUMN mac_no ADD GENERATED ALWAYS AS IDENTITY (
    SEQUENCE NAME public."Maclar_mac_no_seq"
    START WITH 1 INCREMENT BY 1 NO MINVALUE NO MAXVALUE CACHE 1
);

CREATE TABLE public."Oyuncular" (
    oyuncu_no integer NOT NULL,
    takim_no integer NOT NULL,
    adi character varying CONSTRAINT "Oyuncular_ad_not_null" NOT NULL,
    soyadi character varying CONSTRAINT "Oyuncular_soyad_not_null" NOT NULL,
    mevki character varying NOT NULL,
    uyruk character varying NOT NULL,
    kayit_tarihi character varying NOT NULL
);

ALTER TABLE public."Oyuncular" ALTER COLUMN oyuncu_no ADD GENERATED ALWAYS AS IDENTITY (
    SEQUENCE NAME public."Oyuncular_oyuncu_no_seq"
    START WITH 1 INCREMENT BY 1 NO MINVALUE NO MAXVALUE CACHE 1
);

CREATE TABLE public."Profesyonel_Oyuncular" (
    oyuncu_no integer NOT NULL,
    prof_lisans_no integer NOT NULL,
    sozlesme_baslangic date NOT NULL,
    sozlesme_bitis date NOT NULL,
    maas integer,
    bonservis integer,
    menajer character varying
);

CREATE SEQUENCE public.puan_durumu_puan_no_seq
    START WITH 1 INCREMENT BY 1 NO MINVALUE NO MAXVALUE CACHE 1;

CREATE TABLE public."Puan_Durumu" (
    puan_no integer DEFAULT nextval('public.puan_durumu_puan_no_seq'::regclass) NOT NULL,
    takim_no integer NOT NULL,
    lig_no integer NOT NULL,
    sezon_no integer NOT NULL,
    oynanan_mac integer DEFAULT 0 NOT NULL,
    galibiyet integer DEFAULT 0 NOT NULL,
    beraberlik integer DEFAULT 0 NOT NULL,
    maglubiyet integer DEFAULT 0 NOT NULL,
    atilan_gol_sayisi integer DEFAULT 0 NOT NULL,
    yenilen_gol_sayisi integer DEFAULT 0 NOT NULL,
    averaj integer DEFAULT 0 NOT NULL,
    toplam_puan integer DEFAULT 0 NOT NULL
);

CREATE TABLE public."Sakatliklar" (
    sakatlik_no integer NOT NULL,
    oyuncu_no integer NOT NULL,
    sakatlik_turu character varying NOT NULL,
    baslangic_tarihi date NOT NULL,
    bitis_tarihi date
);

ALTER TABLE public."Sakatliklar" ALTER COLUMN sakatlik_no ADD GENERATED ALWAYS AS IDENTITY (
    SEQUENCE NAME public."Sakatliklar_sakatlik_no_seq"
    START WITH 1 INCREMENT BY 1 NO MINVALUE NO MAXVALUE CACHE 1
);

CREATE TABLE public."Sezonlar" (
    sezon_no integer NOT NULL,
    sezon_adi character varying NOT NULL,
    baslangic_tarihi date NOT NULL,
    bitis_tarihi date NOT NULL
);

ALTER TABLE public."Sezonlar" ALTER COLUMN sezon_no ADD GENERATED ALWAYS AS IDENTITY (
    SEQUENCE NAME public."Sezonlar_sezon_no_seq"
    START WITH 1 INCREMENT BY 1 NO MINVALUE NO MAXVALUE CACHE 1
);

CREATE TABLE public."Stadyumlar" (
    stadyum_no integer NOT NULL,
    stadyum_adi character varying NOT NULL,
    kapasite integer NOT NULL,
    sehir character varying NOT NULL,
    zemin character varying NOT NULL,
    insa_yili integer
);

ALTER TABLE public."Stadyumlar" ALTER COLUMN stadyum_no ADD GENERATED ALWAYS AS IDENTITY (
    SEQUENCE NAME public."Stadyumlar_stadyum_no_seq"
    START WITH 1 INCREMENT BY 1 NO MINVALUE NO MAXVALUE CACHE 1
);

CREATE TABLE public."Takimlar" (
    takim_no integer NOT NULL,
    stadyum_no integer,
    adi character varying NOT NULL,
    sehir character varying NOT NULL,
    kurulus_yili integer,
    renkler character varying,
    baskan_adi character varying,
    aktif_mi boolean DEFAULT true NOT NULL
);

ALTER TABLE public."Takimlar" ALTER COLUMN takim_no ADD GENERATED ALWAYS AS IDENTITY (
    SEQUENCE NAME public."Takimlar_takim_no_seq"
    START WITH 1 INCREMENT BY 1 NO MINVALUE NO MAXVALUE CACHE 1
);

CREATE TABLE public."Transferler" (
    transfer_no integer NOT NULL,
    oyuncu_no integer NOT NULL,
    eski_takim_no integer NOT NULL,
    yeni_takim_no integer NOT NULL,
    tarih date NOT NULL,
    tur character varying NOT NULL,
    bedel integer NOT NULL
);

CREATE SEQUENCE public."Transferler_transfer_no_seq"
    AS integer START WITH 1 INCREMENT BY 1 NO MINVALUE NO MAXVALUE CACHE 1;

ALTER SEQUENCE public."Transferler_transfer_no_seq" OWNED BY public."Transferler".transfer_no;
ALTER TABLE ONLY public."Transferler" ALTER COLUMN transfer_no SET DEFAULT nextval('public."Transferler_transfer_no_seq"'::regclass);

-- ==========================================
-- 3. ÖRNEK KAYITLAR (DML - INSERT INTO)
-- ==========================================

INSERT INTO public."Antrenorler" (antrenor_no, takim_no, adi, soyadi, lisans_tipi, sozlesme_bitis) OVERRIDING SYSTEM VALUE VALUES (1, 1, 'Vincenzo', 'İtaliano', 'UEFA Pro', '2028-06-30');
INSERT INTO public."Cezalar" (ceza_no, oyuncu_no, mac_no, ceza_turu, dakika, aciklama, kac_mac_men_cezasi) OVERRIDING SYSTEM VALUE VALUES (2, 2, 2, 'Kırmızı Kart', 90, 'Maç istatistiklerinde kırmızı kart görüldüğü için otomatik oluşturulan disiplin cezası.', 1);
INSERT INTO public."Hakemler" (hakem_no, adi, soyadi, lisans_seviyesi) OVERRIDING SYSTEM VALUE VALUES (1, 'Mehmet', 'Türkmen', 'Üst Klasman');
INSERT INTO public."Istatistikler" (oyuncu_no, mac_no, gol_sayisi, asist_sayisi, sari_kart_sayisi, kirmizi_kart_sayisi) VALUES (6, 2, 1, 0, 0, 0);
INSERT INTO public."Ligler" (lig_no, lig_adi, ulke, seviye, ana_sponsor) OVERRIDING SYSTEM VALUE VALUES (1, 'Trendyol 1. Lig', 'Türkiye', 'Profesyonel', 'Trendyol');
INSERT INTO public."Mac_Hakemleri" (mac_no, hakem_no, gorev_tipi) VALUES (2, 1, 'Orta Hakem');
INSERT INTO public."Maclar" (mac_no, lig_no, ev_sahibi_no, deplasman_no, stadyum_no, sezon_no, mac_tarihi, mac_saati, ev_sahibi_skor, deplasman_takim_skor, durum) OVERRIDING SYSTEM VALUE VALUES (2, 1, 1, 2, 1, 1, '2026-09-15', '20:00:00', 1, 0, true);

INSERT INTO public."Oyuncular" (oyuncu_no, takim_no, adi, soyadi, mevki, uyruk, kayit_tarihi) OVERRIDING SYSTEM VALUE VALUES (1, 1, 'Leandro ', 'Trossard', 'Forvet', 'Belçika', '2026-07-15');
INSERT INTO public."Oyuncular" (oyuncu_no, takim_no, adi, soyadi, mevki, uyruk, kayit_tarihi) OVERRIDING SYSTEM VALUE VALUES (2, 2, 'Milan', 'Skriniar', 'Defans', 'Slovakya', '2025-07-31');
INSERT INTO public."Oyuncular" (oyuncu_no, takim_no, adi, soyadi, mevki, uyruk, kayit_tarihi) OVERRIDING SYSTEM VALUE VALUES (6, 1, 'Dusan', 'Vlahoviç', 'Santrafor', 'Sırbistan', '2026-08-13');

INSERT INTO public."Profesyonel_Oyuncular" (oyuncu_no, prof_lisans_no, sozlesme_baslangic, sozlesme_bitis, maas, bonservis, menajer) VALUES (2, 19321, '2025-07-31', '2029-06-30', 8000000, 6000000, NULL);
INSERT INTO public."Profesyonel_Oyuncular" (oyuncu_no, prof_lisans_no, sozlesme_baslangic, sozlesme_bitis, maas, bonservis, menajer) VALUES (1, 19958, '2026-07-15', '2029-06-30', 6500000, 18000000, 'Dirk Hebel');
INSERT INTO public."Profesyonel_Oyuncular" (oyuncu_no, prof_lisans_no, sozlesme_baslangic, sozlesme_bitis, maas, bonservis, menajer) VALUES (6, 20046, '2026-08-13', '2029-06-30', 22220000, 32000000, 'Darko Ristic');

INSERT INTO public."Puan_Durumu" (puan_no, takim_no, lig_no, sezon_no, oynanan_mac, galibiyet, beraberlik, maglubiyet, atilan_gol_sayisi, yenilen_gol_sayisi, averaj, toplam_puan) VALUES (4, 1, 1, 1, 1, 1, 0, 0, 1, 0, 1, 3);
INSERT INTO public."Puan_Durumu" (puan_no, takim_no, lig_no, sezon_no, oynanan_mac, galibiyet, beraberlik, maglubiyet, atilan_gol_sayisi, yenilen_gol_sayisi, averaj, toplam_puan) VALUES (5, 2, 1, 1, 1, 0, 0, 1, 0, 1, -1, 0);
INSERT INTO public."Puan_Durumu" (puan_no, takim_no, lig_no, sezon_no, oynanan_mac, galibiyet, beraberlik, maglubiyet, atilan_gol_sayisi, yenilen_gol_sayisi, averaj, toplam_puan) VALUES (6, 3, 1, 1, 0, 0, 0, 0, 0, 0, 0, 0);
INSERT INTO public."Puan_Durumu" (puan_no, takim_no, lig_no, sezon_no, oynanan_mac, galibiyet, beraberlik, maglubiyet, atilan_gol_sayisi, yenilen_gol_sayisi, averaj, toplam_puan) VALUES (7, 7, 1, 1, 0, 0, 0, 0, 0, 0, 0, 0);

INSERT INTO public."Sakatliklar" (sakatlik_no, oyuncu_no, sakatlik_turu, baslangic_tarihi, bitis_tarihi) OVERRIDING SYSTEM VALUE VALUES (1, 1, 'Adale Yırtığı', '2026-09-10', NULL);
INSERT INTO public."Sezonlar" (sezon_no, sezon_adi, baslangic_tarihi, bitis_tarihi) OVERRIDING SYSTEM VALUE VALUES (1, '2026-2027', '2026-08-10', '2027-05-30');
INSERT INTO public."Stadyumlar" (stadyum_no, stadyum_adi, kapasite, sehir, zemin, insa_yili) OVERRIDING SYSTEM VALUE VALUES (1, 'Tüpraş Stadyumu', 28154, 'İstanbul', 'Hibrit Çim', 2017);

INSERT INTO public."Takimlar" (takim_no, stadyum_no, adi, sehir, kurulus_yili, renkler, baskan_adi, aktif_mi) OVERRIDING SYSTEM VALUE VALUES (3, NULL, 'Kapanan Kulüp SK', 'İstanbul', 1990, 'Mavi-Beyaz', 'Ali Veli', false);
INSERT INTO public."Takimlar" (takim_no, stadyum_no, adi, sehir, kurulus_yili, renkler, baskan_adi, aktif_mi) OVERRIDING SYSTEM VALUE VALUES (1, 1, 'Beşiktaş', 'İstanbul', 1965, 'Siyah-Beyaz', 'Cumhur Genç', true);
INSERT INTO public."Takimlar" (takim_no, stadyum_no, adi, sehir, kurulus_yili, renkler, baskan_adi, aktif_mi) OVERRIDING SYSTEM VALUE VALUES (2, NULL, 'Fenerbahçe', 'İstanbul', 1966, 'Sarı-Lacivert', 'Recep Durul', true);
INSERT INTO public."Takimlar" (takim_no, stadyum_no, adi, sehir, kurulus_yili, renkler, baskan_adi, aktif_mi) OVERRIDING SYSTEM VALUE VALUES (7, NULL, 'Galatasaray', 'İstanbul', NULL, 'Sarı-Kırmızı', NULL, true);

SELECT pg_catalog.setval('public."Antrenorler_antrenor_no_seq"', 1, true);
SELECT pg_catalog.setval('public."Cezalar_ceza_no_seq"', 3, true);
SELECT pg_catalog.setval('public."Hakemler_hakem_no_seq"', 1, true);
SELECT pg_catalog.setval('public."Ligler_lig_no_seq"', 4, true);
SELECT pg_catalog.setval('public."Maclar_mac_no_seq"', 2, true);
SELECT pg_catalog.setval('public."Oyuncular_oyuncu_no_seq"', 6, true);
SELECT pg_catalog.setval('public."Sakatliklar_sakatlik_no_seq"', 2, true);
SELECT pg_catalog.setval('public."Sezonlar_sezon_no_seq"', 1, true);
SELECT pg_catalog.setval('public."Stadyumlar_stadyum_no_seq"', 3, true);
SELECT pg_catalog.setval('public."Takimlar_takim_no_seq"', 7, true);
SELECT pg_catalog.setval('public."Transferler_transfer_no_seq"', 4, true);
SELECT pg_catalog.setval('public.puan_durumu_puan_no_seq', 7, true);

-- ==========================================
-- 4. KISITLAMALAR (PK, UNIQUE, FK) VE TETİKLEYİCİLER
-- ==========================================

ALTER TABLE ONLY public."Amator_Oyuncular" ADD CONSTRAINT "Amator_Oyuncular_pkey" PRIMARY KEY (oyuncu_no);
ALTER TABLE ONLY public."Antrenorler" ADD CONSTRAINT "Antrenorler_pkey" PRIMARY KEY (antrenor_no);
ALTER TABLE ONLY public."Cezalar" ADD CONSTRAINT "Cezalar_pkey" PRIMARY KEY (ceza_no);
ALTER TABLE ONLY public."Hakemler" ADD CONSTRAINT "Hakemler_pkey" PRIMARY KEY (hakem_no);
ALTER TABLE ONLY public."Istatistikler" ADD CONSTRAINT "Istatistikler_pkey" PRIMARY KEY (oyuncu_no, mac_no);
ALTER TABLE ONLY public."Ligler" ADD CONSTRAINT "Ligler_pkey" PRIMARY KEY (lig_no);
ALTER TABLE ONLY public."Mac_Hakemleri" ADD CONSTRAINT "Mac_Hakemleri_pkey" PRIMARY KEY (hakem_no, mac_no);
ALTER TABLE ONLY public."Maclar" ADD CONSTRAINT "Maclar_pkey" PRIMARY KEY (mac_no);
ALTER TABLE ONLY public."Oyuncular" ADD CONSTRAINT "Oyuncular_pkey" PRIMARY KEY (oyuncu_no);
ALTER TABLE ONLY public."Profesyonel_Oyuncular" ADD CONSTRAINT "Profesyonel_Oyuncular_pkey" PRIMARY KEY (oyuncu_no);
ALTER TABLE ONLY public."Puan_Durumu" ADD CONSTRAINT "Puan_Durumu_pkey" PRIMARY KEY (sezon_no, takim_no);
ALTER TABLE ONLY public."Sakatliklar" ADD CONSTRAINT "Sakatliklar_pkey" PRIMARY KEY (sakatlik_no);
ALTER TABLE ONLY public."Sezonlar" ADD CONSTRAINT "Sezonlar_pkey" PRIMARY KEY (sezon_no);
ALTER TABLE ONLY public."Stadyumlar" ADD CONSTRAINT "Stadyumlar_pkey" PRIMARY KEY (stadyum_no);
ALTER TABLE ONLY public."Takimlar" ADD CONSTRAINT "Takimlar_pkey" PRIMARY KEY (takim_no);
ALTER TABLE ONLY public."Transferler" ADD CONSTRAINT "Transferler_pkey" PRIMARY KEY (transfer_no);

ALTER TABLE ONLY public."Amator_Oyuncular" ADD CONSTRAINT "unique_Amator_Oyuncular_amator_lisans_no" UNIQUE (amator_lisans_no);
ALTER TABLE ONLY public."Antrenorler" ADD CONSTRAINT "unique_Antrenorler_takim_no" UNIQUE (takim_no);
ALTER TABLE ONLY public."Ligler" ADD CONSTRAINT "unique_Ligler_lig_adi" UNIQUE (lig_adi);
ALTER TABLE ONLY public."Profesyonel_Oyuncular" ADD CONSTRAINT "unique_Profesyonel_Oyuncular_prof_lisans_no" UNIQUE (prof_lisans_no);
ALTER TABLE ONLY public."Sezonlar" ADD CONSTRAINT "unique_Sezonlar_sezon_adi" UNIQUE (sezon_adi);

CREATE TRIGGER trg_kirmizi_kart_otomatik_ceza AFTER INSERT ON public."Istatistikler" FOR EACH ROW WHEN ((new.kirmizi_kart_sayisi > 0)) EXECUTE FUNCTION public.fn_kirmizi_kart_ceza_ekle();
CREATE TRIGGER trg_mac_durum_senkronize BEFORE INSERT OR UPDATE OF ev_sahibi_skor, deplasman_takim_skor, durum ON public."Maclar" FOR EACH ROW EXECUTE FUNCTION public.fn_mac_durum_senkronize();
CREATE TRIGGER trg_mac_sonucu_puan_guncelle AFTER INSERT OR UPDATE OF ev_sahibi_skor, deplasman_takim_skor, durum ON public."Maclar" FOR EACH ROW EXECUTE FUNCTION public.fn_puan_durumu_guncelle();
CREATE TRIGGER trg_mac_takim_kontrol BEFORE INSERT OR UPDATE OF ev_sahibi_no, deplasman_no ON public."Maclar" FOR EACH ROW EXECUTE FUNCTION public.fn_mac_takim_kontrol();
CREATE TRIGGER trg_oyuncu_mac_takim_kontrol BEFORE INSERT OR UPDATE ON public."Istatistikler" FOR EACH ROW EXECUTE FUNCTION public.fn_oyuncu_mac_takim_kontrol();
CREATE TRIGGER trg_puan_durumu_oto BEFORE INSERT ON public."Puan_Durumu" FOR EACH ROW EXECUTE FUNCTION public.fn_puan_durumu_oto();
CREATE TRIGGER trg_sakat_oyuncu_engelle BEFORE INSERT ON public."Istatistikler" FOR EACH ROW EXECUTE FUNCTION public.fn_sakat_oyuncu_kontrol();
CREATE TRIGGER trg_sakat_oyuncu_istatistik BEFORE INSERT OR UPDATE ON public."Istatistikler" FOR EACH ROW EXECUTE FUNCTION public.fn_sakat_oyuncu_istatistik_engelle();
CREATE TRIGGER trg_yeni_takim_puan_durumu AFTER INSERT ON public."Takimlar" FOR EACH ROW EXECUTE FUNCTION public.fn_yeni_takim_puan_durumu();

ALTER TABLE ONLY public."Mac_Hakemleri" ADD CONSTRAINT "link_Hakemler_Mac_Hakemleri" FOREIGN KEY (hakem_no) REFERENCES public."Hakemler"(hakem_no) MATCH FULL ON UPDATE CASCADE ON DELETE RESTRICT;
ALTER TABLE ONLY public."Maclar" ADD CONSTRAINT "link_Ligler_Maclar" FOREIGN KEY (lig_no) REFERENCES public."Ligler"(lig_no) MATCH FULL ON UPDATE CASCADE ON DELETE RESTRICT;
ALTER TABLE ONLY public."Cezalar" ADD CONSTRAINT "link_Maclar_Cezalar" FOREIGN KEY (mac_no) REFERENCES public."Maclar"(mac_no) MATCH FULL ON UPDATE CASCADE ON DELETE CASCADE;
ALTER TABLE ONLY public."Istatistikler" ADD CONSTRAINT "link_Maclar_Istatistikler" FOREIGN KEY (mac_no) REFERENCES public."Maclar"(mac_no) MATCH FULL ON UPDATE CASCADE ON DELETE CASCADE;
ALTER TABLE ONLY public."Mac_Hakemleri" ADD CONSTRAINT "link_Maclar_Mac_Hakemleri" FOREIGN KEY (mac_no) REFERENCES public."Maclar"(mac_no) MATCH FULL ON UPDATE CASCADE ON DELETE CASCADE;
ALTER TABLE ONLY public."Amator_Oyuncular" ADD CONSTRAINT "link_Oyuncular_Amator_Oyuncular" FOREIGN KEY (amator_lisans_no) REFERENCES public."Oyuncular"(oyuncu_no) MATCH FULL ON UPDATE CASCADE ON DELETE CASCADE;
ALTER TABLE ONLY public."Cezalar" ADD CONSTRAINT "link_Oyuncular_Cezalar" FOREIGN KEY (oyuncu_no) REFERENCES public."Oyuncular"(oyuncu_no) MATCH FULL ON UPDATE CASCADE ON DELETE RESTRICT;
ALTER TABLE ONLY public."Istatistikler" ADD CONSTRAINT "link_Oyuncular_Istatistikler" FOREIGN KEY (oyuncu_no) REFERENCES public."Oyuncular"(oyuncu_no) MATCH FULL ON UPDATE CASCADE ON DELETE RESTRICT;
ALTER TABLE ONLY public."Profesyonel_Oyuncular" ADD CONSTRAINT "link_Oyuncular_Profesyonel_Oyuncular" FOREIGN KEY (oyuncu_no) REFERENCES public."Oyuncular"(oyuncu_no) MATCH FULL ON UPDATE CASCADE ON DELETE CASCADE;
ALTER TABLE ONLY public."Sakatliklar" ADD CONSTRAINT "link_Oyuncular_Sakatliklar" FOREIGN KEY (oyuncu_no) REFERENCES public."Oyuncular"(oyuncu_no) MATCH FULL ON UPDATE CASCADE ON DELETE CASCADE;
ALTER TABLE ONLY public."Transferler" ADD CONSTRAINT "link_Oyuncular_Transferler" FOREIGN KEY (oyuncu_no) REFERENCES public."Oyuncular"(oyuncu_no) MATCH FULL ON UPDATE CASCADE ON DELETE RESTRICT;
ALTER TABLE ONLY public."Maclar" ADD CONSTRAINT "link_Sezonlar_Maclar" FOREIGN KEY (sezon_no) REFERENCES public."Sezonlar"(sezon_no) MATCH FULL ON UPDATE CASCADE ON DELETE RESTRICT;
ALTER TABLE ONLY public."Puan_Durumu" ADD CONSTRAINT "link_Sezonlar_Puan_Durumu" FOREIGN KEY (sezon_no) REFERENCES public."Sezonlar"(sezon_no) MATCH FULL ON UPDATE CASCADE ON DELETE CASCADE;
ALTER TABLE ONLY public."Maclar" ADD CONSTRAINT "link_Stadyumlar_Maclar" FOREIGN KEY (stadyum_no) REFERENCES public."Stadyumlar"(stadyum_no) MATCH FULL ON UPDATE CASCADE ON DELETE RESTRICT;
ALTER TABLE ONLY public."Takimlar" ADD CONSTRAINT "link_Stadyumlar_Takimlar" FOREIGN KEY (stadyum_no) REFERENCES public."Stadyumlar"(stadyum_no) MATCH FULL ON UPDATE CASCADE ON DELETE SET NULL;
ALTER TABLE ONLY public."Antrenorler" ADD CONSTRAINT "link_Takimlar_Antrenorler" FOREIGN KEY (takim_no) REFERENCES public."Takimlar"(takim_no) MATCH FULL ON UPDATE CASCADE ON DELETE RESTRICT;
ALTER TABLE ONLY public."Maclar" ADD CONSTRAINT "link_Takimlar_Maclar_Deplasman" FOREIGN KEY (deplasman_no) REFERENCES public."Takimlar"(takim_no) MATCH FULL ON UPDATE CASCADE ON DELETE RESTRICT;
ALTER TABLE ONLY public."Maclar" ADD CONSTRAINT "link_Takimlar_Maclar_Ev" FOREIGN KEY (ev_sahibi_no) REFERENCES public."Takimlar"(takim_no) MATCH FULL ON UPDATE CASCADE ON DELETE RESTRICT;
ALTER TABLE ONLY public."Oyuncular" ADD CONSTRAINT "link_Takimlar_Oyuncular" FOREIGN KEY (takim_no) REFERENCES public."Takimlar"(takim_no) MATCH FULL ON UPDATE CASCADE ON DELETE RESTRICT;
ALTER TABLE ONLY public."Puan_Durumu" ADD CONSTRAINT "link_Takimlar_Puan_Durumu" FOREIGN KEY (takim_no) REFERENCES public."Takimlar"(takim_no) MATCH FULL ON UPDATE CASCADE ON DELETE RESTRICT;
