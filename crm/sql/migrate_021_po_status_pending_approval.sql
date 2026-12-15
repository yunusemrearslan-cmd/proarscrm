-- ============================================================
-- Proars CRM - purchase_orders.status: 'pending_approval' (021)
-- Gerekçe: onay akışı bir PO'yu onay bekliyor durumuna aldığında
-- purchase_orders.status sütununa 'pending_approval' yazılıyor; ancak
-- sütun bu üyeyi tanımadığı için MySQL strict mode altında yazım
-- "Data truncated for column 'status'" (SQLSTATE 01000 / 1265) hatasıyla
-- düşüyordu. Bu dosya üyeyi enum'a ekler.
--
-- approval_status sütunu migrate_020 ile zaten dört üyeli hale getirildi;
-- burada yalnızca status sütunu genişletilir.
-- ============================================================

ALTER TABLE `purchase_orders`
    MODIFY COLUMN `status`
        ENUM('pending','pending_approval','confirmed','received','cancelled')
        NOT NULL DEFAULT 'pending';
