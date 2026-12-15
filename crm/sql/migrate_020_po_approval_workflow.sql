-- ============================================================
-- Proars CRM - Satın Alma Onay Akışı (020)
-- Gerekçe: purchase_orders.approval_status, içe aktarılan şemada tek
-- üyeli olarak tanımlanmıştı:
--     enum('pending_approval,approved,received,cancelled')
-- Bu tanımda tek geçerli değer virgüllü metnin tamamıdır; bu yüzden
-- 'approved' / 'pending_approval' yazımları sessizce '' olarak
-- kırpılıyordu (strict mode kapalı) ve onay durumu hiç saklanmıyordu.
-- Bu dosya enum'u dört ayrı üyeye çevirir.
--
-- Onay akışının kendisi (adımlar, tutar bantları, onaylayıcılar,
-- eskale süreleri) settings.po_workflow_config anahtarında JSON olarak
-- tutulur; ek tablo/sütun gerekmez.
-- ============================================================

ALTER TABLE `purchase_orders`
    MODIFY COLUMN `approval_status`
        ENUM('pending_approval','approved','received','cancelled') NULL DEFAULT NULL;

-- Bozuk enum yüzünden '' olarak kırpılmış eski kayıtlar onay bekliyor sayılır.
UPDATE `purchase_orders` SET `approval_status` = 'pending_approval' WHERE `approval_status` = '';
