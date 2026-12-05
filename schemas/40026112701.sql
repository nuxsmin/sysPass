DELIMITER $$

-- Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

CREATE TABLE IF NOT EXISTS `TotpEnrollment`
(
    `userId`       smallint(5) unsigned NOT NULL,
    `payload`      varbinary(512)       NOT NULL,
    `protectedKey` varbinary(512)       NOT NULL,
    PRIMARY KEY (`userId`),
    CONSTRAINT `fk_TotpEnrollment_userId` FOREIGN KEY (`userId`) REFERENCES `User` (`id`) ON DELETE CASCADE
) ENGINE = InnoDB$$
