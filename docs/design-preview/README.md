# Proars CRM + IT SM — Tasarım İyileştirme Önizlemesi

Bu klasör **sadece öneri/önizlemedir**. Canlı uygulama dosyalarına (`crm/`, `itsm/`) dokunulmadı.
Onay sonrası `preview.css` içindeki kurallar `crm/assets/css/style.css` üzerine uyarlanacak.

## Önizleme sayfaları
- `index.html` — tasarım dili özeti ve sayfa bağlantıları
- `dashboard.html` — CRM kontrol paneli
- `list-quotes.html` — CRM liste/tablo ekranı (Teklifler)
- `form-product.html` — CRM form ekranı (Ürün formu)
- `reports.html` — CRM rapor ekranı
- `itsm-tickets.html` — IT SM çağrı listesi
- `itsm-ticket.html` — IT SM çağrı detayı
- `preview.css` — önerilen ortak stil

## E-posta özel klasörleri (kapsam)
- Önizlemede hazır gelen “Teklifler” ve “Sözleşmeler” klasörleri kaldırıldı; şemada varsayılan özel klasör yoktur.
- Canlıda kullanıcı, sol paneldeki “Özel Klasörler” yanındaki “+” ile klasör oluşturur (`mail_folders` tablosu).
- Mail, okuma bölmesindeki klasör taşıma işlemiyle elle bu klasöre alınır (`mail_messages.custom_folder`).
- Modül kayıtlarıyla otomatik eşleme yoktur; klasörler yalnızca kullanıcıya özel düzenleme amaçlıdır.

## Ekran görüntüleri (`screenshots/`)
`index.png`, `dashboard.png`, `list-quotes.png`, `form-product.png`, `reports.png`,
`itsm-tickets.png`, `itsm-ticket.png`, `dashboard-mobile.png`, `itsm-tickets-mobile.png`

## Mevcut durumda tespit edilen sorunlar (17.12.2026)
- CRM ekranları 1366px genişlikte yatay kaydırma üretiyor: `scrollWidth` 2022–2023px (menü tek satırda taşıyor).
- 12px altı yazılar: rozetler 9.9–11.5px, KPI etiketi 11.8px, kullanıcı rolü 10.6px, menü rozeti 9.9px.
- KPI kartları 4 sütunlu ızgarada 11 karta bölünüp son satırda boşluk bırakıyor; acil durumlar (SLA ihlali, süresi dolmuş) görsel olarak öne çıkmıyor.
- Tablolar Bootstrap `.table` ile tutarsız (başlık kontrastı düşük, satır yüksekliği değişken); ITSM tablolarında `.table-app` kullanılmıyor.
- Cam (blur) efektleri ve açık mavi zeminler üzerinde soluk metinler var.

## Uygulama planı (onay sonrası, 4 adım)
1. `crm/assets/css/style.css`: tipografi ölçeği (min 12px), koyu muted metin, kart/KPI/tablo/form/rozet/badge stilleri, taşma düzeltmeleri, mobil kurallar.
2. `crm/includes/header.php` ve `itsm/includes/header.php`: menü sadeleştirme (fazla bağlantılar "Diğer" menüsünde) ve taşma önleme; ortak sınıflar.
3. `crm/includes/footer.php`, `itsm/includes/footer.php`: footer hizası ve küçük yazı boyutları.
4. Ekran bazlı rötuşlar: dashboard KPI grupları/durum renkleri, ITSM badge sınıfları (`bg-*` → soft AA renkleri), form etiketleri.
Sonrasında tüm ekranlar HTTP + ekran görüntüsü + taşma/min font kontrolüyle doğrulanır.
