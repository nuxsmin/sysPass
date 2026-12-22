-- Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

CREATE TABLE IF NOT EXISTS `NotificationRemoval`
(
    `notificationId` INT UNSIGNED NOT NULL PRIMARY KEY,
    `removedBy` SMALLINT UNSIGNED NOT NULL,
    `removedAt` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT `fk_NotificationRemoval_notification` FOREIGN KEY (`notificationId`) REFERENCES `Notification` (`id`) ON DELETE CASCADE
) ENGINE = InnoDB
$$

CREATE TABLE IF NOT EXISTS `NotificationDismissal`
(
    `notificationId` INT UNSIGNED NOT NULL,
    `recipientId` SMALLINT UNSIGNED NOT NULL,
    `dismissedAt` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`notificationId`, `recipientId`),
    CONSTRAINT `fk_NotificationDismissal_notification` FOREIGN KEY (`notificationId`) REFERENCES `Notification` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_NotificationDismissal_recipient` FOREIGN KEY (`recipientId`) REFERENCES `User` (`id`) ON DELETE CASCADE
) ENGINE = InnoDB
$$
