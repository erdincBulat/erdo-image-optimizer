# Erdo Image Optimizer 3.0.1 → 3.1 planı

_2027-01-01. Faz 1 (teşhis) çıktısı. Ortamlar: yerel WP 7.2 / PHP 8.3 / GD, staging WP 7.1.5 / PHP 8.5 / Imagick 7.1.2 / LiteSpeed._

**Durum:** Faz 1–3 tamamlandı (2027-01-01): A1–A5, B1–B11, C1–C5, D1, D4 `trunk/` içinde düzeltildi, sürüm 3.0.1 oldu, henüz yayımlanmadı. Sırada 3.0.1 yayını, sonra Faz 4.

Kanıt sütunu: **Ö** = çalıştırılıp ölçüldü, **K** = kod okumasıyla bulundu (düzeltmeden önce testle doğrulanacak).

## Faz 1 bulguları

### A. Veri güvenliği
| # | Bulgu | Kanıt |
|---|---|---|
| A1 | Toplu karantina kullanımdaki görselleri de taşıyor: `post_excerpt` (WooCommerce kısa açıklaması), terim açıklaması, yalnızca ID tutan seçenekler (ör. `woocommerce_placeholder_image`), ACF seçenek sayfası, kullanıcı meta'sı | Ö (iki ortamda) |
| A2 | ACF terim alanı (ID) canlı izlemede bulunuyor, tam yeniden kurulumda kayboluyor | Ö |
| A3 | Aynı dosyayı paylaşan iki kayıt (WPML/Polylang medya çevirisi): kullanılmayan kopya karantinaya alınınca ya da asıl görsel yeniden adlandırılınca diğeri kırılıyor | Ö |
| A4 | `uninstall.php`, `erdo_%` ile başlayan her seçeneği siliyor; Client Preview, Draft Links ve CRA Compliance ayarları da gider | Ö (eşleşen liste; silme çalıştırılmadı) |
| A5 | Multisite'ta kaldırma yalnızca geçerli siteyi temizliyor, diğer sitelerde karantinadaki görseller görünmez kalır | K |

### B. Ön yüz ve dönüştürme
| # | Bulgu | Kanıt |
|---|---|---|
| B1 | `<picture>` sarmalı çekirdek Galeri bloğunun kırpmasını bozuyor (202x404 yerine 202x101). `picture.erdo-picture{display:contents}` düzeltiyor | Ö |
| B2 | Imagick'te AVIF kalite ayarı etkisiz (q30–q95 aynı bayt). `setCompressionQuality()` gerekiyor | Ö |
| B3 | GD'de AVIF, WebP ile aynı kalite değerini kullanınca her seferinde büyük çıkıp atılıyor (4/4 fotoğraf; yüklemede 19/19 dosya). AVIF için ayrı ölçek gerekli (q60'ta 0/4 atıldı) | Ö |
| B4 | Akıllı kalite Imagick'te hiçbir şey yapmıyor | Ö |
| B5 | "AVIF + WebP" (önerilen mod) animasyonlu GIF'i tümden atlıyor; yalnız WebP seçilince 242 KB → 42 KB | Ö |
| B6 | EXIF yön bilgisi olan, döndürülmemiş JPEG'lerin WebP kopyası yan yatıyor | Ö |
| B7 | "EXIF/GPS temizle" yalnızca ana dosyayı temizliyor: `-scaled` öncesi orijinal ve 6/6 alt boyut kamera verisini koruyor | Ö |
| B8 | Yükleme senkron: 12 MP görselde AVIF+WebP +5,1 sn. 7.1/7.2 tarayıcı içi yüklemede orijinal önce boşuna kodlanıyor (+3,6 sn) | Ö (kodlama süresi), K (akış) |
| B9 | Kuyruk ilk 25 görseli tek AJAX isteğinde işliyor (≈2 dk olabilir); bir görsel PHP'yi düşürürse aynı parti sonsuza dek tekrar edilir | K |
| B10 | GD yolunda `wp_raise_memory_limit( 'image' )` yok | K |
| B11 | PHP 8.5: `imagedestroy()` uyarısı | Ö |

**Faz 3'te ek olarak bulunan ve düzeltilenler**
- C3 yalnızca çirkin ad değil, kırık görsel demekti: `%d0%ba.jpg` adlı dosyaya tarayıcı ulaşamıyor (404). Imagick ise `%d0`'u sıra numarası sandığı için alt boyutları hiç yazmamış. Güncelleme sonrası `erdo_upgrade_task` bu görselleri onarıyor.
- Elementor gibi JSON içinde `\u043a…` ile yazılmış Latin dışı URL'ler "kullanılmıyor" sayılıyordu (veri güvenliği).
- "EXIF temizle" animasyonlu GIF orijinallerini yeniden yazıyordu; artık hiçbir dosya yeniden kodlanmıyor.
- C5: `gpt-5-mini` 11.12.2026'da kapandı, `gpt-4.1-mini` 14.01.2027'de kapanıyor.

### C. SEO puanı ve AI
| # | Bulgu | Kanıt |
|---|---|---|
| C1 | Latin dışı alfabelerde her alt metin 5/40 alıyor (ru, el, ar, ja, zh, he, hi, ko) | Ö |
| C2 | Yanlış alarm: 3 kez "the"/"and" = anahtar kelime listesi; "WhatsApp logo", "screenshot", "received" geçen alt metin = kamera adı | Ö |
| C3 | Sihirbazın açtığı "Clean file names", Latin dışı adları `%d0%ba…jpg` yapıyor; bu adlar yeniden adlandırılamıyor | Ö |
| C4 | AI, REST ve cron isteklerinde uygun ara boyut yoksa fatal veriyor (`wp_tempnam()` yüklü değil) | Ö |
| C5 | Model tercih listesi eski (`claude-haiku-4-5`, `gemini-2.5-flash`) | K |

### D. Uyumluluk, ürün, görünürlük
- D1. Güncel Plugin Check **hata** veriyor: `Tested up to: 7.1 < 7.2`.
- D2. Yazılmamış 3.0 maddeleri: E1 Medya Kütüphanesi/editör, E2 yayın öncesi kontrol, E3 kopya tespiti, E5 Site Health, E7 Abilities API.
- D3. Mağaza araması: "image sitemap" 48, "avif" 52, "unused images" 54, "image optimizer" 56, "alt text" 60, "image seo" 100. "optimize images" ve "webp avif converter" aramalarında ilk 300'de yok.
- D4. `25-migration` paketindeki 4 yerel hata: test verisi Windows ters eğik çizgisini kaybediyor gibi görünüyordu; Linux kapsayıcılarında hepsi geçti, eklenti sorunu değil (Faz 2).

## Fazlar
| Faz | İçerik | Çıktı |
|---|---|---|
| 1 | Teşhis | bu belge ✔ |
| 2 | A1–A5, B1, D1, D4 + regresyon testleri (Docker kapsayıcılarında) | 3.0.1 (bölüm 1) ✔ |
| 3 | B2–B11, C1–C5 + testler | 3.0.1 yayına hazır ✔ |
| 4 | E1 + E2: Medya Kütüphanesi, görsel bloğu, yayın öncesi kontrol | 3.1 |
| 5 | E3, E5, E7 | 3.1 |
| 6 | Mağaza: metin, ekran görüntüleri, banner. Görseller Claude in Chrome ile Gemini/Flow (Nano Banana) | 3.1 |
| 7 | Tam test matrisi, paket, yayın (SVN commit kullanıcıda) | 3.1 |

Her fazın sonunda rapor verilir, commit ve sonraki faz için onay beklenir.
