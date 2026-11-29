-- OPTIONAL hardening (needs TRIGGER privilege; with binary logging also log_bin_trust_function_creators=1 or SUPER).
DELIMITER //
CREATE TRIGGER wallet_txn_no_update BEFORE UPDATE ON wallet_transactions FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='wallet_transactions is append-only'//
CREATE TRIGGER wallet_txn_no_delete BEFORE DELETE ON wallet_transactions FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='wallet_transactions is append-only'//
DELIMITER ;
