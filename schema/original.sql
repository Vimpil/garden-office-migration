-- The database as the old application left it. Nothing here is good; everything here is in use.
CREATE TABLE members (
    id     INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name   VARCHAR(80) NOT NULL DEFAULT '',
    joined VARCHAR(10) NOT NULL DEFAULT ''          -- "24.03.2011", typed by hand
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4;

CREATE TABLE plots (
    nr     INT NOT NULL PRIMARY KEY,
    area   FLOAT NOT NULL DEFAULT 0,                -- square meters
    member INT NOT NULL DEFAULT 0,                  -- 0 = free
    since  VARCHAR(10) NOT NULL DEFAULT '',         -- also typed by hand
    extras VARCHAR(100) NOT NULL DEFAULT ''         -- "water,shed"
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4;
