/**
 * Lig Stüdyosu - İstemci Tarafı Etkileşim, Canlı Arama ve Düzenleme Motoru
 */

const StudioEditor = {
    formuDoldur(veri, onEk) {
        if (!veri || typeof veri !== 'object') return;
        Object.keys(veri).forEach((kolon) => {
            const el = document.getElementById(onEk + kolon);
            if (!el) return;

            let deger = veri[kolon];
            if (deger === true || deger === 't') deger = 'true';
            if (deger === false || deger === 'f') deger = 'false';

            el.value = deger !== null && deger !== undefined ? String(deger) : '';
        });
    },

    ac(panelId, veriJson, onEk, pkInputId = null, pkDeger = null) {
        const veri = typeof veriJson === 'string' ? JSON.parse(veriJson) : veriJson;

        if (pkInputId) {
            const pkEl = document.getElementById(pkInputId);
            if (pkEl) {
                pkEl.value = typeof pkDeger === 'object' ? JSON.stringify(pkDeger) : (pkDeger ?? '');
            }
        }

        this.formuDoldur(veri, onEk);

        const panel = document.getElementById(panelId);
        if (panel && window.bootstrap) {
            bootstrap.Collapse.getOrCreateInstance(panel).show();
            panel.scrollIntoView({ behavior: 'smooth', block: 'center' });
        }
    }
};

function metinNormalize(str) {
    return (str || '')
        .toString()
        .toLocaleLowerCase('tr-TR')
        .trim();
}

function initCanliArama() {
    const aramaKutulari = document.querySelectorAll('[data-live-search]');

    aramaKutulari.forEach((input) => {
        const hedefSecici = input.dataset.target;
        const sayacSecici = input.dataset.countTarget || null;
        const kapsayici = document.querySelector(hedefSecici);
        if (!kapsayici) return;

        const filtrele = () => {
            const aranan = metinNormalize(input.value);
            const ogeler = kapsayici.querySelectorAll('[data-search-item]');
            let gorunenSayi = 0;

            ogeler.forEach((oge) => {
                const icerik = metinNormalize(oge.dataset.searchText || oge.textContent);
                const eslesti = aranan === '' || icerik.includes(aranan);
                oge.style.display = eslesti ? '' : 'none';
                if (eslesti) gorunenSayi++;
            });

            if (sayacSecici) {
                const sayacEl = document.querySelector(sayacSecici);
                if (sayacEl) sayacEl.textContent = gorunenSayi + ' Kayıt';
            }
        };

        input.addEventListener('input', filtrele);
    });
}

function initTransferAkilliKontrol() {
    const oyuncuSelect = document.getElementById('transferOyuncuSecimi');
    const eskiTakimSelect = document.getElementById('eskiTakimSecimi');
    const yeniTakimSelect = document.getElementById('yeniTakimSecimi');
    const bedelInput = document.getElementById('transferBedelInput');
    const onizlemeKutu = document.getElementById('transferCanliOnizleme');

    if (!oyuncuSelect) return;

    const guncelle = () => {
        const seciliOyuncuOpt = oyuncuSelect.options[oyuncuSelect.selectedIndex];
        const mevcutTakimNo = seciliOyuncuOpt ? (seciliOyuncuOpt.dataset.takimNo || '') : '';
        const oyuncuAdi = seciliOyuncuOpt ? (seciliOyuncuOpt.dataset.oyuncuAd || seciliOyuncuOpt.text) : '-';

        if (eskiTakimSelect) {
            eskiTakimSelect.value = mevcutTakimNo;
        }

        // Aynı kulübü hedef kulüp listesinde pasifleştir
        if (yeniTakimSelect) {
            Array.from(yeniTakimSelect.options).forEach((opt) => {
                const ayniKulup = mevcutTakimNo !== '' && opt.value === mevcutTakimNo;
                opt.disabled = ayniKulup;
                if (ayniKulup && opt.selected) {
                    const ilkUygun = Array.from(yeniTakimSelect.options).find((o) => !o.disabled);
                    if (ilkUygun) yeniTakimSelect.value = ilkUygun.value;
                }
            });
        }

        // Canlı transfer önizleme kartını güncelle
        if (onizlemeKutu) {
            const eskiAd = eskiTakimSelect && eskiTakimSelect.selectedIndex >= 0 && eskiTakimSelect.value !== ''
                ? eskiTakimSelect.options[eskiTakimSelect.selectedIndex].text
                : 'Serbest / Kulüpsüz';
            const yeniAd = yeniTakimSelect && yeniTakimSelect.selectedIndex >= 0
                ? yeniTakimSelect.options[yeniTakimSelect.selectedIndex].text
                : '-';
            const hamBedel = bedelInput ? parseFloat(bedelInput.value || '0') : 0;
            const bedelMetin = hamBedel > 0
                ? new Intl.NumberFormat('tr-TR').format(hamBedel) + ' €'
                : 'Bedelsiz';

            const elOyuncu = onizlemeKutu.querySelector('[data-preview-oyuncu]');
            const elEski = onizlemeKutu.querySelector('[data-preview-eski]');
            const elYeni = onizlemeKutu.querySelector('[data-preview-yeni]');
            const elBedel = onizlemeKutu.querySelector('[data-preview-bedel]');

            if (elOyuncu) elOyuncu.textContent = oyuncuAdi;
            if (elEski) elEski.textContent = eskiAd;
            if (elYeni) elYeni.textContent = yeniAd;
            if (elBedel) elBedel.textContent = bedelMetin;
        }
    };

    oyuncuSelect.addEventListener('change', guncelle);
    if (eskiTakimSelect) eskiTakimSelect.addEventListener('change', guncelle);
    if (yeniTakimSelect) yeniTakimSelect.addEventListener('change', guncelle);
    if (bedelInput) bedelInput.addEventListener('input', guncelle);

    guncelle();
}

function initIstatistikGrafik() {
    const canvas = document.getElementById('golKartGrafigi');
    if (!canvas || typeof Chart === 'undefined') return;

    try {
        const payload = JSON.parse(canvas.dataset.chartPayload || '{}');
        if (!payload.labels || payload.labels.length === 0) return;

        new Chart(canvas, {
            type: 'bar',
            data: {
                labels: payload.labels,
                datasets: [
                    {
                        label: 'Gol',
                        data: payload.goller || [],
                        backgroundColor: '#2d6a4f',
                        borderRadius: 6
                    },
                    {
                        label: 'Asist',
                        data: payload.asistler || [],
                        backgroundColor: '#95d5b2',
                        borderRadius: 6
                    }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: {
                        position: 'bottom',
                        labels: { boxWidth: 12, usePointStyle: true }
                    }
                },
                scales: {
                    y: {
                        beginAtZero: true,
                        ticks: { stepSize: 1 }
                    },
                    x: {
                        grid: { display: false }
                    }
                }
            }
        });
    } catch (err) {
        console.error('Grafik verisi çözümlenemedi:', err);
    }
}

document.addEventListener('DOMContentLoaded', () => {
    initCanliArama();
    initTransferAkilliKontrol();
    initIstatistikGrafik();
});