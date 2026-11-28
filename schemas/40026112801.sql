-- Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

CREATE TABLE IF NOT EXISTS `TotpWebState`
(
    `userId`        SMALLINT UNSIGNED NOT NULL,
    `resetMarker`   VARBINARY(16)     NULL,
    `attemptWindow` BIGINT UNSIGNED   NOT NULL DEFAULT 0,
    `attempts`      TINYINT UNSIGNED  NOT NULL DEFAULT 0,
    `lastTotpStep`  BIGINT UNSIGNED   NULL,
    PRIMARY KEY (`userId`),
    CONSTRAINT `fk_TotpWebState_userId` FOREIGN KEY (`userId`) REFERENCES `User` (`id`) ON DELETE CASCADE
) ENGINE = InnoDB
$$
