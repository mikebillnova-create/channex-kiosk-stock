CREATE TABLE room_stock (room_type_id VARCHAR(36) NOT NULL, night DATE NOT NULL, free INT NOT NULL, dirty TINYINT NOT NULL DEFAULT 0, PRIMARY KEY (room_type_id, night));
CREATE TABLE kiosk_booking (ref VARCHAR(80) NOT NULL PRIMARY KEY, source VARCHAR(8) NOT NULL, room_type_id VARCHAR(36) NOT NULL, arrival DATE NOT NULL, departure DATE NOT NULL, status VARCHAR(10) NOT NULL);
