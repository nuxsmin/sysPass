-- Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

CREATE TABLE IF NOT EXISTS `NotificationRead`
(
    `notificationId` INT UNSIGNED      NOT NULL,
    `recipientId`    SMALLINT UNSIGNED NOT NULL,
    PRIMARY KEY (`notificationId`, `recipientId`),
    KEY `idx_NotificationRead_recipient` (`recipientId`),
    CONSTRAINT `fk_NotificationRead_notification` FOREIGN KEY (`notificationId`) REFERENCES `Notification` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_NotificationRead_recipient` FOREIGN KEY (`recipientId`) REFERENCES `User` (`id`) ON DELETE CASCADE
) ENGINE = InnoDB
$$

-- Only individual notices identify a single historical recipient.
INSERT INTO NotificationRead (notificationId, recipientId)
SELECT id, userId FROM Notification
WHERE checked = 1 AND userId IS NOT NULL AND sticky = 0 AND onlyAdmin = 0
ON DUPLICATE KEY UPDATE recipientId = NotificationRead.recipientId
$$
