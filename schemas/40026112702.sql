DELIMITER $$

-- Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

CREATE TABLE IF NOT EXISTS `TotpRecoverySet`
(
    `userId`               smallint(5) unsigned NOT NULL,
    `enrollmentGeneration` varbinary(23)       NOT NULL,
    `setGeneration`        varbinary(23)       NOT NULL,
    PRIMARY KEY (`userId`),
    CONSTRAINT `fk_TotpRecoverySet_userId` FOREIGN KEY (`userId`) REFERENCES `TotpEnrollment` (`userId`) ON DELETE CASCADE
) ENGINE = InnoDB$$

CREATE TABLE IF NOT EXISTS `TotpRecoveryVerifier`
(
    `userId`   smallint(5) unsigned NOT NULL,
    `slot`     tinyint unsigned     NOT NULL,
    `verifier` varbinary(255)       NOT NULL,
    PRIMARY KEY (`userId`, `slot`),
    CONSTRAINT `fk_TotpRecoveryVerifier_userId` FOREIGN KEY (`userId`) REFERENCES `TotpRecoverySet` (`userId`) ON DELETE CASCADE
) ENGINE = InnoDB$$
