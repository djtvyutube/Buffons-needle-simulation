# Buffon'un Kibrit Deneyi — Canlı Sayısal Simülasyon

[English](README.md) | Türkçe

Georges-Louis Leclerc, Comte de Buffon'un 1777 tarihli iğne problemini (kibrit deneyi) arka planda sürekli çalıştıran, yakınsamayı ve istatistiksel doğrulama testlerini canlı olarak görselleştiren, isteğe bağlı kriptografik doğrulamalı WebGPU/WebGL2 GPU hesaplama desteği sunan web uygulaması.

## Matematiksel Temel

Aralarındaki dik uzaklık $d$ olan paralel doğrular üzerine uzunluğu $L = d$ olan bir kibrit rastgele bırakıldığında, kibritin herhangi bir doğruyu kesme olasılığı:

$$P = \frac{2L}{\pi d} = \frac{2}{\pi} \approx 0.63661977$$

$N$ atışta $K$ kesişim gözlendiğinde deneysel $\pi$ kestirimi:

$$\hat{\pi} = \frac{2N}{K}$$

- **Döngüsellikten kaçınma:** Atış simülasyonunda `math.pi`, `sin` veya `cos` kullanılmaz; birim daire reddetme örneklemesi ($u^2 + v^2 \le 1$) kullanılır.
- **Çift rastgelelik (Dual-RNG XOR):** Sunucu motoru `NumPy PCG64DXSM ⊕ os.urandom` (64-bit XOR), tarayıcı GPU çekirdeği ise `Xoshiro128++ ⊕ PCG-RXS-M-XS` (32-bit XOR) kullanır.

## Yapılandırma (`config.json`)

Sunucu yöneticisi dışarıdan doğrulamalı GPU katkısı alınıp alınmayacağını doğrudan `config.json` içinden `true` / `false` olarak belirleyebilir:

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

`"allow_external_gpu_contributions": false` yapıldığında sunucu dışarıdan gelen tüm GPU katkı isteklerini HTTP 403 ile reddeder ve arayüzdeki otomatik gönderim kutucuğu kapatılır (yerel GPU hesaplama çalışmaya devam eder).

## Güvenlik ve Kriptografik GPU Doğrulaması

- Tüm gizli anahtarlar (`.hmac_secret`), tek kullanımlık iş biletleri, hız sınırlayıcı ve doğrulama kuyruğu web kökünün **dışında** (`/tmp/kibritdeneyi_secure`, `0770`) tutulur; HTTP üzerinden erişilemez.
- IP'ye bağlı HMAC-SHA256 `X-Kibrit-Token`, `Sec-Fetch-Site`, `Origin`, `Referer`, `X-Requested-With`, tek aktif bilet (seçici gönderim / cherry-picking koruması), gönderimler arası minimum 3 sn bekleme ve 4 hatalı denemede 15 dakikalık otomatik IP engelleme uygulanır.
- Her pencerede tüm turların `SHA-256` workgroup taahhüdü alınır; sunucu taahhütten sonra rastgele workgroup'lar seçer ve `engine.py` + `verify_gpu.py` ile bit-düzeyinde yeniden hesaplayarak doğrular.

## Kurulum ve Çalıştırma

```bash
pip install -r requirements.txt
chmod +x engine.py verify_gpu.py manage.sh

mkdir -p data
chgrp -R www data
chmod -R 775 data

./manage.sh start     # Arka plan motorunu başlatır (~500.000 atış/sn)
./manage.sh status    # Canlı hız, toplam atış ve anlık pi değerini gösterir
./manage.sh restart   # Motoru verileri koruyarak yeniden başlatır
./manage.sh stop      # Verileri kaydederek güvenli kapatır
./manage.sh reset     # Deney verilerini sıfırlayıp en baştan başlatır
```

## Lisans

MIT Lisansı — ayrıntılar için [LICENSE](LICENSE) dosyasına bakın.
