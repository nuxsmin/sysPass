-- Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

CREATE TABLE IF NOT EXISTS `TotpWebSessionGeneration`
(
    `userId` SMALLINT UNSIGNED NOT NULL,
    `generation` VARBINARY(32) NOT NULL,
    PRIMARY KEY (`userId`),
    CONSTRAINT `fk_TotpWebSessionGeneration_userId` FOREIGN KEY (`userId`) REFERENCES `User` (`id`) ON DELETE CASCADE
) ENGINE = InnoDB
$$

INSERT INTO `TotpWebSessionGeneration` (`userId`, `generation`)
SELECT `userId`, LOWER(HEX(`resetMarker`)) FROM `TotpWebState` WHERE `resetMarker` IS NOT NULL
ON DUPLICATE KEY UPDATE `generation` = `TotpWebSessionGeneration`.`generation`
$$
