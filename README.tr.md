# Buffon'un Kibrit Deneyi

[English](README.md) | Türkçe

Buffon'un 1777 tarihli iğne (kibrit) probleminin kesintisiz Monte Carlo simülasyonu. Arka planda çalışan bir Python servisi sürekli atış yapar, $\pi$ yakınsamasını ve istatistiksel testleri canlı olarak izler; isteğe bağlı olarak ziyaretçilerden WebGPU veya WebGL2 üzerinden kriptografik doğrulamalı GPU katkısı kabul eder.

**Canlı Demo:** https://gokayhub.xyz/kibritdeneyi/

---

## Deney Nasıl Çalışır?

Düzlem üzerinde aralarında $d = 1$ birim uzaklık bulunan paralel doğrulara, uzunluğu $L = 1$ olan bir kibrit rastgele konum ve açıyla bırakılır. Kibritin herhangi bir doğruyu kesme olasılığı:

$$P = \frac{2L}{\pi d} = \frac{2}{\pi} \approx 0.63661977$$

$N$ atışta $K$ kesişim gözlendiğinde deneysel $\pi$ kestirimi:

$$\hat{\pi} = \frac{2N}{K}$$

### Döngüsellikten Kaçınma

Rastgele açı üretirken `math.pi`, `sin` veya `cos` kullanmak, zaten hesaplanmaya çalışılan $\pi$ sayısını deneye önceden sokmak anlamına gelir. Bunun yerine hem sunucu motoru hem de GPU çekirdeği $[-1, 1]^2$ karesinden düzgün $(u, v)$ noktaları örnekler ve birim daire dışındakileri ($u^2 + v^2 > 1$ veya $(0, 0)$) reddeder. Kabul edilen $(u, v)$ vektörü trigonometri kullanmadan düzgün rastgele yön verir.

### Çift Rastgelelik (Dual-RNG XOR)

Tek bir sözde rastgele sayı üretecine bağımlı kalmamak için her atışta iki bağımsız kaynak bit düzeyinde XOR ile birleştirilir:

- **Sunucu (`engine.py`):** 64-bit `NumPy PCG64DXSM` ile Linux çekirdeğinin CSPRNG kaynağı (`os.urandom`) XOR'lanır ve 53-bit IEEE-754 düzgün ondalık sayılara dönüştürülür.
- **Tarayıcı GPU (`index.php`):** 32-bit `Xoshiro128++` ile Weyl sayaçlı `PCG-RXS-M-XS` özeti XOR'lanır. Doğru kesişimi `sqrt`, bölme veya trigonometri olmadan $4 d^2 (u^2 + v^2) \le v^2$ koşuluyla test edilir ($d$: kibrit merkezinin en yakın doğruya uzaklığı).

### Canlı İstatistikler ve Geçmiş

Motor, $\hat{\pi}$ kestiriminin yanında şu metrikleri anlık hesaplar:

- **%95 Wilson güven aralığı** (gerçek $\pi$ değeri bilinmeden, yalnızca $N$ ve $K$ üzerinden).
- **Deneysel dikey izdüşüm** $\mathbb{E}[|\sin\theta|]$ ve **binom Z-skoru**.
- 5 paralel doğru ve $10^\circ$'lik 18 açı dilimi için **standartlaştırılmış artıklar** $z_i = (O_i - E) / \sqrt{E}$ ile **$\chi^2$ uyum iyiliği testleri**.
- **Hibrit geçmiş:** $10^2$'den $10^{11}$'e kadar logaritmik dönüm noktalarını son anlık kayıtlarla birleştirir; böylece yakınsama grafikleri her ölçekte okunaklı kalır.

---

## Mimari

```
engine.py (Python + NumPy servisi, ~500 bin atış/sn)
   ├── canlı durum yazar   ──▶ data/state.json
   ├── geçmişi kaydeder    ──▶ data/kibrit.db (SQLite)
   └── GPU kuyruğunu denetler ──▶ /tmp/kibritdeneyi_secure/gpu_queue/
                                         ▲
api.php (JSON API ve GPU doğrulama) ─────┘
   ▲
index.php (Web arayüzü, canlı grafikler, WebGPU/WebGL2 çalıştırıcı)
```

Gizli anahtar (`.hmac_secret`), aktif GPU biletleri, hız sınırlayıcı kayıtları ve doğrulama kuyruğu web kökünün **dışında** `/tmp/kibritdeneyi_secure` (`0770`, `KIBRIT_SECURE_DIR` ile değiştirilebilir) dizininde tutulur; HTTP üzerinden erişilemez.

---

## Doğrulamalı GPU Katkısı

Ziyaretçiler simülasyonu kendi GPU'larında yerel olarak istedikleri zaman çalıştırabilir. `config.json` içinde `allow_external_gpu_contributions` açıksa, doğrulanan sonuçları ortak deney toplamına da gönderebilirler.

İşler uyarlanabilir zaman pencerelerinde ($\Delta t = \max(4\text{sn}, \min(30\text{sn}, T/10))$) akar ve her pencere dört aşamalı doğrulamadan geçer:

1. **Oturum ve Köken Bağlama:** Her sayfa yüklemesinde IP'ye bağlı HMAC-SHA256 `X-Kibrit-Token` üretilir; `Sec-Fetch-Site`, `Origin`, `Referer` ve `X-Requested-With: KibritClient` başlıklarıyla birlikte kontrol edilir.
2. **Bilet ve Tohum (`gpu_challenge`):** Sunucu 4 adet CSPRNG 32-bit ana tohum ve HMAC imzalı tek kullanımlık bilet verir (seçici gönderimi / cherry-picking'i önlemek için IP başına en fazla 1 aktif bilet).
3. **SHA-256 Taahhüdü (`gpu_commit`):** Tarayıcı, hangi workgroup'ların denetleneceğini bilmeden önce her turdaki tüm workgroup sonuçlarının `SHA-256` özetini sunucuya gönderir. Sunucu binom kabul sayılarını kontrol eder ve denetlenecek turlarla workgroup kimliklerini rastgele seçer.
4. **Bit Düzeyinde Yeniden Hesaplama (`gpu_verify_submit`):** Tarayıcı yalnızca denetlenecek turların sonucunu açar. `engine.py` ve `verify_gpu.py`, seçilen workgroup'lar için aynı 32-bit `Xoshiro128++ ⊕ PCG` shader algoritmasını NumPy ile yeniden çalıştırır. En ufak uyuşmazlıkta paket reddedilir; 4 hatalı denemede IP 15 dakika engellenir.

---

## Yapılandırma (`config.json`)

```json
{
  "allow_external_gpu_contributions": true,
  "gpu_min_submit_cooldown_sec": 3.0,
  "gpu_min_window_throws": 1000,
  "gpu_max_passes_per_window": 256,
  "engine_batch_size": 100000,
  "engine_tick_interval": 0.20,
  "default_language": "auto"
}
```

| Anahtar | Varsayılan | Açıklama |
| --- | --- | --- |
| `allow_external_gpu_contributions` | `true` | Dışarıdan GPU katkısını açar veya kapatır. `false` olduğunda GPU uç noktaları HTTP 403 döner ve arayüzdeki gönderim seçeneği gizlenir (yerel GPU modu çalışmaya devam eder). |
| `gpu_min_submit_cooldown_sec` | `3.0` | Aynı IP'den gelen GPU gönderimleri arasındaki en az bekleme süresi (saniye). |
| `gpu_min_window_throws` | `1000` | Gönderilecek bir GPU penceresi için gereken en az atış sayısı. |
| `gpu_max_passes_per_window` | `256` | Tek bir GPU penceresinde izin verilen en fazla shader turu (`16–512` aralığına sınırlanır). |
| `engine_batch_size` | `100000` | `engine.py` motorunun her adımda simüle ettiği atış sayısı. |
| `engine_tick_interval` | `0.20` | Motor adımları arasındaki bekleme süresi (`100000 / 0.20sn` ≈ 500.000 atış/sn). |
| `default_language` | `"auto"` | Arayüz dili: `"auto"` (tarayıcı dili), `"tr"` veya `"en"`. |

---

## Kurulum Rehberi

### Gereksinimler

- Linux sunucu
- Python 3.10+ ve `numpy>=1.26.0`
- PHP 8.1+ (`sqlite3`, `json`, `hash` eklentileri)
- Apache (`AllowOverride All` açık) veya Nginx

### 1. Dosyaları Yerleştirin ve Bağımlılıkları Kurun

```bash
git clone <depo-adresi> kibritdeneyi
cd kibritdeneyi
pip install -r requirements.txt
chmod +x engine.py verify_gpu.py manage.sh
```

### 2. Dizin İzinlerini Ayarlayın

Web sunucusu kullanıcısının (genellikle `www` veya `www-data`) `data/` ve güvenli kuyruk dizinine okuma/yazma yetkisi olmalıdır:

```bash
mkdir -p data
chgrp -R www data        # Debian/Ubuntu'da 'www' yerine 'www-data' yazın
chmod -R 775 data
```

> Web sunucunuz `www` dışında bir grupla çalışıyorsa `manage.sh` içindeki `chgrp www` satırını kendi grubunuza göre güncelleyin.

### 3. Web Sunucusu Ayarı

- **Apache:** Projeyle gelen `.htaccess` dosyası dizin listelemeyi kapatır ve `.py`, `.sh`, `.db`, `.log`, `.pid`, `.lock`, `.tmp`, `.md`, `.txt` ile nokta dosyalarına HTTP erişimini engeller.
- **Nginx:** Dahili dosyalara doğrudan erişimi kapatmak için sunucu bloğunuza şu kuralı ekleyin:

```nginx
location ~* (^/\.|\.(py|sh|db|log|pid|lock|tmp|md|txt)$) {
    deny all;
}
```

### 4. Motoru Başlatın ve Yönetin

```bash
./manage.sh start     # Arka plan simülasyon motorunu başlatır
./manage.sh status    # PID, toplam atış, canlı pi kestirimi ve hızı gösterir
./manage.sh restart   # Mevcut verileri koruyarak motoru yeniden başlatır
./manage.sh stop      # Verileri kaydederek güvenli kapatır
./manage.sh reset     # Tüm deney verilerini sıfırlayıp en baştan başlatır
```

`config.json` dosyasını değiştirmeden başlatma sırasında hız ayarı geçilebilir:

```bash
BATCH_SIZE=200000 INTERVAL=0.20 ./manage.sh restart
```

---

## Proje Yapısı

```
kibritdeneyi/
├── config.json       # Motor hızı, dil ve GPU katkı ayarları
├── engine.py         # Arka plan Python + NumPy simülasyon motoru
├── verify_gpu.py     # 32-bit GPU workgroup rastgele denetim doğrulayıcısı
├── api.php           # Canlı JSON API ve kriptografik GPU doğrulama uç noktaları
├── index.php         # Web arayüzü (otomatik TR/EN, otomatik tema, WebGPU/WebGL2)
├── manage.sh         # Servis yönetim betiği (start/stop/restart/status/reset)
├── requirements.txt  # Python bağımlılıkları
├── .htaccess         # Apache için dahili dosya erişim kısıtlamaları
├── README.md         # İngilizce dokümantasyon
├── README.tr.md      # Türkçe dokümantasyon
├── LICENSE           # MIT Lisansı
└── data/             # Çalışma durumu, SQLite geçmişi, PID ve günlükler (gitignore)
```

---

## Lisans

MIT Lisansı — ayrıntılar için [LICENSE](LICENSE) dosyasına bakın.
