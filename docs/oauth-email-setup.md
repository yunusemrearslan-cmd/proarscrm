# Gmail ve Outlook için OAuth hazırlığı

Bu belge, e-posta hesaplarını OAuth ile bağlamak için gereken adımları anlatır.
OAuth akışı artık kodlandı: callback uç noktası, token değişimi/yenileme ve XOAUTH2 (IMAP/SMTP) desteklenir.
Hesap ayarlarında OAuth alanları hazırdır: sağlayıcı, client ID, client secret,
refresh token ve access token bitiş tarihi.

## Ortak bilgiler

- Yönlendirme adresi (redirect URI) önerisi:
  `https://<crm-adresi>/crm/modules/email/oauth_callback.php`
- İstenen izinler (scope):
  - Google: `https://mail.google.com/` (IMAP/SMTP için gerekli tam posta izni)
  - Microsoft: `offline_access`, `https://outlook.office.com/IMAP.AccessAsUser.All`,
    `https://outlook.office.com/SMTP.Send`
- Client secret ve refresh token veritabanında şifreli saklanır. Ekranda gösterilmez.
- OAuth'ta parola yerine erişim belirteci kullanılır. IMAP/SMTP istemcisi
  `AUTH XOAUTH2` ile bağlanmalıdır. Bu adım sonraki turda eklenecek.

## Google (Gmail)

1. Google Cloud Console'da proje açın.
2. "APIs & Services > Library" bölümünde **Gmail API**'yi etkinleştirin.
3. "OAuth consent screen" ayarlarını doldurun (uygulama adı, destek e-postası).
   Test kullanıcısı olarak bağlanacak posta adresini ekleyin.
4. "Credentials > Create credentials > OAuth client ID" seçin.
   Uygulama türü: **Web application**.
5. Yetkili yönlendirme adresi olarak yukarıdaki redirect URI'yi ekleyin.
6. Oluşan **Client ID** ve **Client secret** değerlerini bize iletin.
7. Bağlanacak Gmail adresi ve o hesabın 2 adımlı doğrulama durumunu bildirin.

## Microsoft (Outlook / Microsoft 365)

1. Azure Portal > **Microsoft Entra ID** > App registrations > New registration.
2. Desteklenen hesap türü: kuruma özel ise "Single tenant",
   kişisel Outlook da kullanılacaksa "Multitenant + personal accounts".
3. Redirect URI türü: **Web**, adres yukarıdaki gibi.
4. "Certificates & secrets" bölümünde yeni client secret oluşturun.
   Bitiş tarihini not edin; süresi dolunca yenilenecek.
5. "API permissions" bölümünde Microsoft Graph yerine **Office 365 Exchange Online**
   izinlerini ekleyin: `IMAP.AccessAsUser.All`, `SMTP.Send` ve `offline_access`.
   Kurum yöneticisinden onay (admin consent) isteyin.
6. **Application (client) ID** ve client secret değerini bize iletin.
7. Bağlanacak posta adresini ve kiracı (tenant) bilgisini bildirin.

## Kullanıcıdan istenecekler

- Sağlayıcı: Google veya Microsoft.
- Client ID ve client secret.
- Redirect URI'nin sağlayıcı konsolunda kayıtlı olduğunun onayı.
- Bağlanacak posta adresi.
- Microsoft için tenant ID (kurumsal hesap ise).
- Uygulama yayınlanmıyorsa test kullanıcısı listesine eklendiğinin onayı.

## Durum

1. `oauth_callback.php` uç noktası: yetkilendirme kodu → token değişimi. (tamamlandı)
2. Refresh token ile access token yenileme ve `oauth_expires_at` güncelleme. (tamamlandı)
3. IMAP istemcisinde `AUTH XOAUTH2`, SMTP'de OAuth2 desteği. (tamamlandı)
4. Token yenileme hatası için kullanıcıya "yeniden bağlan" uyarısı. (kısmen: hata günlüğe yazılır)
5. Bağlantı kesme (token iptali) ve denetim kaydı. (henüz yapılmadı)
