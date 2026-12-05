-- Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

CREATE TABLE IF NOT EXISTS `TotpPolicy`
(
    `id`                TINYINT UNSIGNED    NOT NULL,
    `mandatory`         TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
    `sessionGeneration` VARBINARY(32)       NOT NULL DEFAULT '',
    PRIMARY KEY (`id`)
) ENGINE = InnoDB
$$

INSERT INTO `TotpPolicy` (`id`, `mandatory`, `sessionGeneration`)
VALUES (1, 0, '')
ON DUPLICATE KEY UPDATE `id` = `TotpPolicy`.`id`
$$
