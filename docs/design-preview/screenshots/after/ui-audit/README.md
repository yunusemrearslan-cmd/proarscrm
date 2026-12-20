# Arayüz denetimi – modül modül kontrol (20.12.2026)

Tarama: Playwright + Chrome, masaüstü 1366×900 ve mobil 390×844.
Her sayfa için ölçülenler: HTTP durumu, yatay taşma (px), bozuk ikon sayısı, PHP hata/uyarı metni, konsol hatası, 12px altı yazı.

## Ekran görüntüleri

- `before/` – düzeltmelerden önce (68 görüntü: 34 sayfa × 2 genişlik)
- `after/` – düzeltmelerden sonra aynı 68 görüntü
- `extra/` – form, detay, ayar alt sayfası ve ITSM form ekranları (39 sayfa × 2 = 78 görüntü)
- `portal/` – müşteri portalı (7 sayfa × 2 = 14 görüntü; geçici fixture kullanıcısıyla, sonra silindi)

Örnek öncesi/sonrası: `before/crm-purchase-d.png` ↔ `after/crm-purchase-d.png`, `before/crm-products-d.png` ↔ `after/crm-products-d.png`, `before/crm-reports-d.png` ↔ `after/crm-reports-d.png`, `before/itsm-problems-d.png` ↔ `after/itsm-problems-d.png`.

## Bulunan sorunlar ve düzeltmeler

| Modül / sayfa | Sorun | Düzeltme |
| --- | --- | --- |
| Satın Alma – siparişler (`purchase/index.php`) | Header/footer yok, eski standalone HTML, 41 bozuk ikon, mobilde 309px taşma | v2 header/footer, `card`, `table-responsive`, `table-app`, `btn btn-app`, flex-wrap |
| Satın Alma – tedarikçiler (`purchase/vendors.php`) | Çift header/DOCTYPE | Tek header/footer, v2 tablo düzeni |
| Satın Alma – fatura (`purchase/invoice.php`) | Header yok, stilsiz fragment, test amaçlı "Payment History Check" butonu ve deneysel script | Header/footer'lı v2 sayfa (özet kartı + form kartı + tablo), test scripti kaldırıldı |
| Ürünler – form (`products/form.php`) | Header yok, ikon fontu yüklenmiyor, Times New Roman görünüm | `header.php` include edildi |
| Ürünler – liste (`products/index.php`) | Tabloda eksik `Rezerve`/`Kullanılabilir` başlıkları; mobilde 57px taşma | Eksik `<th>` eklendi, buton satırına `flex-wrap` |
| Sipariş formu (`orders/form.php`, `service/form.php`) | Çift DOCTYPE/head/body; `calcAllTotals is not defined` hatası | Sarmalayıcılar temizlendi; `calcAllTotals()` DOMContentLoaded'a alındı |
| Teklifler – form (`quotes/form.php`) | JS içinde `#` ile başlayan yorum → `Invalid or unexpected token` | Yorumlar `//` yapıldı |
| Teklifler – görüntüleme (`quotes/view.php`) | Mobilde 882px taşma (buton satırı wrap etmiyor) | Ortak `.page-header` CSS'i ile butonlar sarılıyor |
| Müşteriler – görüntüleme (`customers/view.php`) | 500: `formatMoney()` null para birimi; geçersiz `bi-note` ikonu | `formatMoney(?string $currency)` güvenli; ikon `bi-journal-text` |
| E-posta (`email/index.php`) | Geçersiz `bi-folder-down` ikonu | `bi-folder2` |
| Raporlar (`crm/reports.php`) | Parse hatası (dosya sonu kesilmiş, kapanış etiketleri yok) | Tablo/kart/footer kapanışları eklendi |
| Rapor verisi (`includes/report_data.php`) | Çift fonksiyon tanımı ve bozuk catch dizisi | Eski kopya silindi, dizi düzeltildi |
| Ayarlar – Mail Log (`settings/mail_log.php`) | Mobilde 655px tablo taşması; `form-select control-sm` yazımı | `table-responsive`, `form-select-sm` |
| Ayarlar – tema (`settings/theme.php`) | Renk seçici inceltilmiş; önizlemede 9.6–11.8px yazılar | CSS düzeltmesi; önizleme en az 12px |
| Ayarlar – panel aralığı | İngilizce etiket | "Panel Yenileme Aralığı (saniye)" |
| Ayarlar – teklif durumları | DB'deki eski `bi-hourglass-half` ikonu boş görünüyor | `dash-and-fixes.css` içinde takma ad (`bi-hourglass-split` glifi) |
| KVKK sayfası | Mobilde 19px taşma | Ortak `.page-header` wrap kuralı |
| İzinler / Roller (`audit`, `permissions`, `portal_roles`) | Geçersiz `bi-arrow-counter-clockwise` | `bi-arrow-counterclockwise` |
| ITSM – sorunlar/değişiklikler/CMDB/bilgi bankası/AI ayarları | 500: `module_helpers.php`, `sla_engine.php`, `ai_client.php` include edilmiyordu | `itsm/includes/auth.php` içinde require edildi |
| ITSM – garanti raporu | Geçersiz `bi-alert-measure` | `bi-exclamation-triangle` |
| Tüm sayfalar – navbar | 1366px'te boşluklar, rozet/bölüm renkleri; bildirim izni kutusu sayfa başlığındaki butonları kapatıyordu | `dash-and-fixes.css` ile tek satır/küçük boşluk, yumuşak rozet renkleri, buton tutarlılığı; izin kutusu sağ alta alındı ve genişliği ekrana göre sınırlandı |
| Tüm sayfalar – yazı boyutu | Yaygın 9.9–11.8px yazılar | `dash-and-fixes.css` güvenlik ağı + iki elle düzeltme (dashboard, tema önizleme) |

## Sonuç

- Ana tarama: 34 sayfa × 2 genişlik = 68/68 sorunsuz (taşma 0, bozuk ikon 0, PHP hatası 0, konsol hatası 0, 12px altı yazı 0).
- Genişletilmiş tarama: 39 sayfa × 2 = 78/78. Hariç tutulan iki adres sayfa değil: `crm/modules/invoices/index.php` (dosya yok, 404) ve `itsm/ai_assist.php` (yalnız POST uç noktası, 405).
- Portal: 7 sayfa × 2 = 14/14 sorunsuz.
- 1366px navbar 2 satırda kalıyor (menüde çok bağlantı var). Taşma/kesme yok; tek satıra indirmek için "Demo Takibi, Belgelerim, Hedef & Prim, KVKK" gibi bağlantıları "Diğer" menüsüne taşıyan menü sadeleştirmesi gerekir. Bu bir tasarım değişikliği olduğu için onay bekliyor.

## Portal turu (20.12.2026)

- Kapsam: giriş (hata durumu dahil), panel, teklifler, teklif detayı, sözleşmeler, siparişler, ticket listesi, yeni ticket, ticket detayı, profil, 2FA. Geçici fixture hesabı, ticket ve teklif kaydı ile test edildi; sonra silindi.
- `portal/ticket_detail.php`, `portal/ticket_new.php`, `portal/tickets.php` sayfaları kendi DOCTYPE/head/body bloklarını yazıp üstüne `portalHeader()` çağırıyordu (iç içe iki HTML belgesi). Bu sarmalayıcılar kaldırıldı; ticket sayfalarında `Ticketlar` sekmesi etkin görünüyor.
- `portal/includes/layout.php`: rozet yazısı en az 12px, `bg-light` rozet kontrastı, `text-warning/success/danger/muted` koyu tonları, bağlantı kontrastı ve birincil butonların tema rengiyle uyumu eklendi. Kart başlıklarındaki başlık/rozet hizası düzeltildi, işlevsiz Chart.js ve kullanılmayan satır içi stiller kaldırıldı.
- `portal/index.php`: giriş kartı mobilde kenarlardan 12px boşluk bırakıyor; giriş butonu ortak `btn-primary` stilini kullanıyor; favicon 404 konsol hatası giderildi.
- Sonuç: 22 kontrol + teklif detayı (2 genişlik) sorunsuz; taşma 0, bozuk ikon 0, PHP hatası 0, konsol hatası 0, 12px altı yazı 0.
- Görüntüler: `portal-before/` ve `portal-after/`.

## Onay sonrası uygulananlar (20.12.2026)

- `itsm/assets/itsm-v2.css` ITSM header'ına bağlandı, tüm ITSM sayfaları v2 katmanıyla çalışıyor.
- CRM navbar'da Demo Takibi, Belgelerim, Hedef & Prim, KVKK & Yedekleme "Diğer" menüsüne taşındı; 1366px navbar tek satır (60px yükseklik). Mobil menü açılışı ve "Diğer" bağlantıları çalışıyor.
- `v2-before/` ve `v2-after/` – ITSM sayfaları + navbar öncesi/sonrası görüntüleri; `v2-after/crm-mobile-menu-open.png` mobil açık menü.
- Son tarama: 71 sayfa × 2 genişlik = 142/142 sorunsuz (taşma 0, bozuk ikon 0, PHP hatası 0, konsol hatası 0, 12px altı yazı 0).
- Ek düzeltme: `crm/modules/settings/mail.php` içindeki iki satır içi 11px yazı 12px yapıldı.
