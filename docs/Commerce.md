# Commerce blocks

## Move actual sales details

For a new order, invoice, shipment or credit memo, keep **Event details** in the design. Insert separate blocks for the summary, billing address, shipping address, payment information, shipping method, items or totals. Move each block on the canvas. A section appears once and uses the active Magento email layout, including calculated totals and the selected document’s item quantities. Shipments have no totals.

The remaining native content stays in Event details. This includes account links, customer notes and shipment tracking. Physical shipping details are omitted on virtual orders. An incompatible theme override keeps its native sales markup in Event details. Check both example and actual-record previews before publishing.

The **Sales content** controls in Event details still apply to item columns, row labels and totals. A section explicitly placed on the canvas takes priority over its visibility setting in Event details.

## Choose catalog references

Select **Choose products** in a Products block to search the current store catalog by SKU or product name. Choose up to six products. A linked product block can use those selections as its starting products. Order-driven **Related products**, **Up-sells** and **Cross-sells** instead start from purchased products. They show enabled, shopper-visible products on the order’s website and omit products already in the order. The order and link positions determine which results appear. Empty recommendations are omitted in delivery.

In **Smart conditions**, choose products, categories or customer groups by name. Matching uses the corresponding Magento SKU or ID. Picker access follows Magento’s catalog, customer group and cart price rule permissions.

## Send coupons, order status and review links

**Coupon offer** uses an active cart price rule with a manually configured primary coupon. The rule must be available to the recipient’s website and customer group. Expired and exhausted codes are skipped. The block does not generate or reserve coupons. Re-select a rule after importing a ZIP from another installation. A regenerated customer message rechecks the live rule before including a coupon. Magento still evaluates cart and product conditions during checkout. Both example and actual-record previews use a sample code to keep the live code private.

**Order timeline** shows the current order status and customer-visible status history in the order store’s time zone. Internal comments do not appear in the block.

**Review request** links purchased, visible products to their Magento review forms when reviews are enabled for the store and the recipient can use the form. **Review excerpt** uses a short excerpt from an approved public review in the order store. Both blocks omit unavailable content. The example preview shows synthetic content.
