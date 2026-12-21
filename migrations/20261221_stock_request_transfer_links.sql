ALTER TABLE sales_stock
    ADD COLUMN request_item_id INT DEFAULT NULL AFTER note,
    ADD KEY idx_sales_stock_request_item (request_item_id);

CREATE TABLE stock_request_item_purchase_items (
    id INT NOT NULL AUTO_INCREMENT,
    request_item_id INT NOT NULL,
    purchase_item_id INT NOT NULL,
    qty INT NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY idx_request_item_purchase_item (request_item_id, purchase_item_id),
    KEY idx_purchase_item (purchase_item_id)
) ENGINE=InnoDB DEFAULT CHARSET=latin1;

UPDATE sales_stock ss
JOIN (
    SELECT ss_match.id, MIN(sri.id) AS request_item_id
    FROM sales_stock ss_match
    JOIN stock_request_items sri
        ON sri.product_id = ss_match.product_id
       AND sri.qty = ss_match.qty
    JOIN stock_requests sr
        ON sr.id = sri.request_id
       AND sr.status = 'approved'
       AND sr.approved_at = ss_match.created_at
    WHERE ss_match.type = 'transfer'
      AND ss_match.request_item_id IS NULL
    GROUP BY ss_match.id
    HAVING COUNT(DISTINCT sri.id) = 1
) matched ON matched.id = ss.id
SET ss.request_item_id = matched.request_item_id;
