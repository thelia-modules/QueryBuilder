# 2.5.0: what the module wrote in cart.discount is kept with the cart, no longer
# in the session of the visitor. The statement can be replayed.

CREATE TABLE IF NOT EXISTS `query_builder_cart_discount`
(
    `cart_id` INTEGER NOT NULL,
    `written` DECIMAL(16,6) DEFAULT 0.000000 NOT NULL,
    `applied` DECIMAL(16,6) DEFAULT 0.000000 NOT NULL,
    `created_at` DATETIME,
    `updated_at` DATETIME,
    PRIMARY KEY (`cart_id`),
    CONSTRAINT `fk_query_builder_cart_discount_cart_id`
        FOREIGN KEY (`cart_id`)
        REFERENCES `cart` (`id`)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
) ENGINE=InnoDB;
