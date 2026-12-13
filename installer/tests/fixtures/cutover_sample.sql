-- A small RG-shaped database for installer/tests/rehearse-cutover.sh.
-- Asterisk realtime tables (columns trimmed to what the scripts read), the tables
-- the engine's grants are checked on, and the engine user with the installer's grants.
CREATE TABLE ps_endpoints (id VARCHAR(40) PRIMARY KEY, transport VARCHAR(40), aors VARCHAR(200),
  auth VARCHAR(40), context VARCHAR(40), allow VARCHAR(200), from_domain VARCHAR(40));
CREATE TABLE ps_auths (id VARCHAR(40) PRIMARY KEY, auth_type VARCHAR(20), username VARCHAR(40), password VARCHAR(80));
CREATE TABLE ps_aors (id VARCHAR(40) PRIMARY KEY, max_contacts INT);
CREATE TABLE ps_contacts (id VARCHAR(255) PRIMARY KEY, uri VARCHAR(255), endpoint VARCHAR(40));
CREATE TABLE ps_endpoint_id_ips (id VARCHAR(40) PRIMARY KEY, endpoint VARCHAR(40), `match` VARCHAR(80));
CREATE TABLE trunks (id INT PRIMARY KEY, name VARCHAR(100), direction VARCHAR(20), from_domain VARCHAR(255) NULL);
CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(100));
CREATE TABLE sip_accounts (id INT PRIMARY KEY, username VARCHAR(40), last_registered_at DATETIME NULL,
  last_registered_ip VARCHAR(45) NULL);
CREATE TABLE call_records (id BIGINT PRIMARY KEY, call_start DATETIME, billsec INT);

INSERT INTO ps_endpoints VALUES
  ('100090', 'transport-udp', '100090', '100090', 'from-internal', 'ulaw,alaw,g729', NULL),
  ('100091', 'transport-udp', '100091', '100091', 'from-internal', 'ulaw,alaw,g729', NULL),
  ('trunk-both-4', 'transport-udp', 'trunk-both-4', NULL, 'from-trunk', 'ulaw,alaw', '10.246.31.4');
INSERT INTO ps_auths VALUES ('100090', 'userpass', '100090', 's1'), ('100091', 'userpass', '100091', 's2');
INSERT INTO ps_aors VALUES ('100090', 2), ('100091', 2), ('trunk-both-4', 1);
INSERT INTO ps_contacts VALUES ('100090;@abc', 'sip:100090@10.0.0.5:5060', '100090');
INSERT INTO ps_endpoint_id_ips VALUES ('trunk-both-4', 'trunk-both-4', '10.243.0.0/16');
INSERT INTO trunks VALUES (4, 'Carrier', 'both', '10.246.31.4');
INSERT INTO users VALUES (1, 'admin');
INSERT INTO sip_accounts VALUES (1, '100090', NULL, NULL), (2, '100091', NULL, NULL);

CREATE USER 'python_svc'@'%' IDENTIFIED BY 'pypw';
GRANT SELECT ON rswitch.* TO 'python_svc'@'%';
GRANT SELECT, INSERT, UPDATE ON rswitch.call_records TO 'python_svc'@'%';
GRANT SELECT, UPDATE ON rswitch.users TO 'python_svc'@'%';
GRANT UPDATE (last_registered_at, last_registered_ip) ON rswitch.sip_accounts TO 'python_svc'@'%';
FLUSH PRIVILEGES;
