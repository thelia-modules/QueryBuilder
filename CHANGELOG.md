# Changelog

All notable changes to this module are documented here.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the module adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [2.5.1] 2026-12-22

### Security
- Build dependencies with a security advisory updated in the lock file. The shipped assets do not change.

## [2.5.0] 2026-12-16

### Upgrade
- `Config/update/2.5.0.sql` creates the table `query_builder_cart_discount`. It runs when the module is refreshed (`php Thelia module:refresh`), from `postUpdate()`, once the core has committed the transaction of the update. The core does not call `postUpdate()` again after a failure, and the module is by then recorded as 2.5.0: if the table is missing, run the script by hand. It can be replayed (`CREATE TABLE IF NOT EXISTS`).
- A cart that still carries a rule amount written by 2.3.0 or 2.4.0 has no row in that table. The amount is recognised on the first point the cart goes through after the upgrade, the payment and the VAT number check included: when the column holds exactly the amount of the rule and the coupons of the core do not account for it, the column is taken as written by the module, and the amount is not added a second time.
- Two such carts are not recognised: one whose rule amount changed since it was written (a rate edited in the back office), and one whose column also holds the amount of another module. If the next step of such a cart after the upgrade is the payment or the VAT number check, without any cart change or checkout selection in between, and no coupon can explain its discount (no code typed in, no automatic promotion declared in the shop), the rule amount is added a second time. Emptying `cart.discount` at the upgrade would settle them, and would also wipe the discounts of the other modules, so the module leaves the column alone. A maintenance window does not avoid it, since the carts outlive it; any cart change or checkout selection settles them.

### Fixed
- The cart discount of an ApplyCartDiscount rule is no longer lost on Thelia 3.4: it is added back wherever the core prices the coupons again, that is on the choice of the delivery module and of the addresses, the switch of sale unit, the lines repriced or removed by the core, the lines adjusted to their combination, the VAT number check, and right before the order is created (`ORDER_PAY`), so the order carries it.
- The rule amount is no longer counted twice by a later request: what was written last is kept with the cart, in the new table `query_builder_cart_discount` (one row per cart, deleted with it), instead of the request, and dropped as soon as something else writes another value in the column. Coupons the core prices again to exactly that total still get the rule amount. A discount the module did not write (a coupon, another module) is left as it is, as the core does.
- The update scripts of the module (`Config/update/*.sql`) run from `postUpdate()` instead of `update()`: a schema change ended the transaction the core opens around `update()`, and the core logged "Module QueryBuilder ended the database transaction of its update()".
- On Thelia 3.5 (the `main` branch of the core), the cart of a quote and a cart rebuilt from an accepted approval request keep the discount that was agreed: the core prices no coupon on them, and a rule now adds nothing to them and takes nothing back. The postage of the cart of a quote is left as agreed too, while a rule can still offer the shipping of an approved cart, as a coupon of the core can. The cart discount fragment of the theme, the API addon and the postage estimate give the same answer.
- A visitor whose session expired and whose cart came back from its cookie keeps the right discount where the core leaves it as it is (`ORDER_PAY`, VAT number check): a rate changed meanwhile replaces the old amount, a rule turned off takes its amount back, and a discount another module wrote is kept, short of the limits the README lists.
- The rule amount is no longer dropped when the core prices the coupons outside any event, which the checkout summary of the Flexy theme asks for on a new session or when the VAT exemption of the cart changes: a visitor back with the cart cookie alone saw the cart page without the rule discount until the next cart change. The module hears the save of the cart of the session (`propel.pre.update.cart`) and puts its amount in the value being written when that value is the coupons as the core prices them. A discount another module writes outside any event is left as written, and gets the rule amount at the next cart change, checkout selection or payment.
- The cart discount listener asks `Session::isUsable()` when the core has it (the 3.4 branch after 3.4.3 opens the session at its first write only), as the core coupon action does: a cart adjusted while it is restored for a visitor back with the cart cookie alone is no longer skipped.
- A failure to apply the discount is logged with its cause.
- Activation is refused on a Thelia older than 3.4, with the message naming the required version: the check still named 3.2, while `Config/module.xml` has required 3.4.0 since 2.3.0.
- The amount of a rule that no longer applies (turned off, conditions no longer met) is taken back from the cart, including on a cart whose lines were adjusted while it was restored.
- The current discount is read from the cart as the core wrote it, even when Propel pools no instances (a Messenger worker).
- A long-running process (Messenger worker) starts each request without the cart discounts resolved or the carts flagged by the previous one.

## [2.4.0] 2026-12-15

### Changed
- `in` and `notIn` on a field with a `values_query` pick the values in a multiselect instead of typing ids in a textarea (`openstudio/query-builder-bundle` 1.2, now required as `^1.2`, built into the editor script). The picked values are stored as an array, which `SqlBuilder` already reads; a list saved before as a comma-separated string reopens in the multiselect.
- A `values_query` falls back to the free input beyond 1000 rows instead of 300: a category tree of a few hundred entries kept every category field (`product_default_category`, `cart_has_category`, `context_category_id`, `context_category_parent_id`, `product_category_title`) on the free input, without any list.

### Added
- `product_category_id` ("Category (ID)") lists the categories, like the other category fields.

## [2.3.0] 2026-11-20

### Changed
- Requires Thelia 3.4 (`<thelia>3.4.0</thelia>`): shops on Thelia 3.2 or 3.3 stay on 2.2.0.

### Fixed
- The kernel boots again on Thelia 3.4: the decorator of the core `PricingActivityChecker` is built on its 3.4 constructor, and every question a public catalog rule answers (`mayPriceBeyondCatalog()`, `mayResolveEffectivePriceFor()`, `pricesDependOnWhoIsAsking()`…) also answers yes while a discount rule is on, since the core no longer asks `hasActivePublicRule()` for them.

## [2.2.0] 2026-11-06

Fixes of the 1.x line (1.4.0 to 1.6.1) carried over to 2.x.

### Added
- Each display action of the hook payload carries its `description` (`null` when empty), a free label for the front: in the `actions` of the API resource and of `query_builder_products()`, and as `action_description` in the `product-list.html.twig` template.

### Fixed
- The negative operators (`!=`, `notIn`, `doesNotContain`, `notBetween`) on a single-valued field keep the rows without a value: they compile to `(field IS NULL OR ...)`. "Brand different from X" no longer drops the products without a brand, and "days since the last order different from 10" now matches a customer without any order.
- "Product bought by the customer in the last 3 months" counts the completed orders only (status neither `not_paid` nor `canceled`): a canceled order no longer counts as a purchase, and the order being created no longer cancels a discount.

## [2.1.1] 2026-10-05

### Fixed
- The back-office pages of the module answered 500 on default-twig 1.2.0, which removed the `token_url()` Twig function: the rule and action forms now carry the CSRF token in a hidden field, never in the URL.
- Uninstalling the module with its data now drops its three tables.
- The back-office hook imported the parser resolver from a namespace the core does not ship.

## [2.1.0] 2026-10-02

Product discounts served through the catalog price contract of the core. Requires Thelia 3.2.

### Added
- The module decorates `Thelia\Domain\Pricing\CatalogPriceResolverInterface` (`DiscountCatalogPriceResolver`): the sale elements of the products an ApplyDiscount rule selects are priced for the visitor the core names, and the core substitutes the price everywhere it prices a sale element (product loops, product page, front product resources, cart lines), applies the customer discount and the tax on top, and freezes the line price on the order.
- The module decorates `Thelia\Domain\Pricing\PricingActivityChecker` (`DiscountPricingActivityChecker`): a running discount rule counts as a public, visitor-dependent pricing, so the core asks the resolver and the shared API cache of the front product collections steps aside while one runs.
- Stackable and non-stackable policies measured against a catalog price rule of the core as they are against a catalog promotion: a non-stackable rule replaces the core rule price only when it is better, a stackable rule applies on top of it and follows its end date.

### Changed
- Requires Thelia 3.2 (`thelia/core` ^3.2, `<thelia>3.2.0</thelia>`); activation is refused on an older core with the message naming the required version.
- The cart discount fragment names the product discount charged on a line by recomputing what the core wrote from it (the module price, then the customer discount) instead of comparing the line with the module's own writing.
- The rules of a discount are evaluated without a current product on every surface: the core asks for a batch of sale elements, never for a page.
- The module is declared stable (`<stability>prod</stability>`).
- Releases are published automatically when the version of `Config/module.xml` changes on `main`.

### Fixed
- A request of the stateless API (no session cookie) no longer fails on a product read: the `QueryBuilderProductOffer` addon and the query builder products endpoint asked the session for the cart and restored it, which created a cart and threw without a session. The runtime context now reads the cart the session names, never restores one, and treats a visit without cart as an empty cart; every session access of the module is guarded the way the core guards its own.

### Removed
- The `PseByProductEvent` and `ModelToResourceEvent` listeners that showed the discount on the product page and on the front product resources, and the cart listener that wrote the discounted price on the cart lines at every cart event: the core does all three from the decorated resolver. Kept, they would stack a stackable discount twice and hand a line priced by a catalog price rule of the core back to the catalog.
- `QueryBuilder\Api\FrontRead`, which only the removed resource listener used.

## [2.0.1] 2026-09-24

### Fixed
- Saving a rule or an action whose tree holds a "list of values" pick on a `:value` field (`product_default_category`, `cart_has_brand`, `cart_has_category`, `context_product_shared_feature_value`) failed with `operator "=" is not allowed for field`. The editor stores that pick as the `=` it stands for, and the compiler only accepted `in` and `notIn` on these fields: an equality on a `:value` expression now compiles as a one-item `in`, `!=` as a one-item `notIn`, each accepted when its inclusion is declared. Such a field may also declare `=` and `!=` outright.

## [2.0.0] 2026-09-16

Port of the module to Thelia 3. The Thelia 2 line (1.x) is maintained on the `thelia2` branch.

### Added
- Back-office screens on the default-twig theme (Twig, Bootstrap 5): rule list, rule in three steps, action screen, entry in the Tools menu. Screens and menu entry follow the right granted on the module itself in the administrator profiles.
- On the rule screen, an (i) mark after each action name opens a popover reading the product selection of the action, the way the action screen does above its editor, followed by its discount rate, free shipping and stackable options when set.
- Condition editor provided by `openstudio/query-builder-bundle` (`QueryBuilderType`, `native` processor, per-field operators), with a readable summary of the tree, a condition counter and the hook grid filtered by context. The editor script and stylesheet are loaded on the rule and action screens only, never on the rule list nor on the rest of the back-office.
- Front rendering through the `theme_hook()` points of Flexy (`ThemeHookInterface`) with a product list template based on the Flexy cross-selling component, overridable by the theme.
- Twig function `query_builder_products()` returning the hook result (ids, offers, actions).
- API Platform resource `GET /api/front/query_builder/products/{hookCode}` with the product resources embedded, and two front addons: `QueryBuilderCartDiscount` on the cart, `QueryBuilderProductOffer` on the products.
- Product discounts applied on the cart lines (promotion columns), with the stackable and non-stackable policies against a catalog promotion.
- Product discounts shown on the product page (`PseByProductEvent`), in the listings and on the front product resources (`ModelToResourceEvent`): the discounted product is read as a promotion at the discounted price, computed with the same policy as the cart lines.
- Discount label shown in the cart discount fragment of the checkout pages, which now lists the product discounts charged on the cart lines.
- Free shipping on `CART_SET_POSTAGE` and through the postage estimator of the core; the delivery options of the delivery step are priced at zero as well, so the option cards and the summary agree.
- Cart discount fragment shown on the checkout pages (`checkout.top`, `cart.bottom`).
- Dictionary fields for the cart products total (`:cart_total`) and the delivery country (`:delivery_country_id`); `--cart-total` and `--delivery-country` options on the debug commands.
- Dictionary fields per context: the selected product against the context product (same brand, shared category, same main category, accessory, same template, same feature value, product already in the cart), the context category and its sub-tree, the context brand; cart fields (line and item counts, product quantity, brands and categories in the cart, promotional line, same brand, shared category or accessory of a cart product) and customer fields (reseller, discount rate, seniority, orders, last order, newsletter, products, brands and categories already bought) available in every context; brand id, main category, new, promotion and stock flags on the product.
- `usage` key on the dictionary fields (`rule`, `action`): a field can be reserved to the trigger conditions of a rule or to the product selection of an action; the editors and `SqlBuilder::validateTree()` honor it.
- Field labels prefixed with their translated group (the part of the code before the first underscore) in the editors.
- `--usage` option on `querybuilder:dictionary`; `--cart`, `--order`, `--category` and `--brand` options on `querybuilder:compile`.
- Flexy hook codes declared per context in the base dictionary.
- English and French translations of every label (`querybuilder` and `querybuilder.bo.default-twig` domains).
- Unit tests (SQL compiler, dictionary, discount arithmetic), a module activation integration test and a GitHub Actions workflow running them on a fresh shop.
- `composer install` at the module root installs the dev dependencies (`thelia/core`, PHPUnit) for the unit suite and static analysis; the module `vendor/` directory and the Propel models are excluded from the service discovery so a checkout linked into a shop keeps booting it.
- Activation is refused on a Thelia 2 core (or a core whose version cannot be read) with a message naming the module version, the minimum core version and the running one; the `<thelia>` bound of `module.xml` alone is not enforced by every 2.x core.

### Changed
- Requires PHP 8.3, Thelia 3 and `openstudio/query-builder-bundle` ^1.1.
- Dictionary overrides are looked up in the directory of each module, wherever Composer installed it.
- A `datetime` field is entered as a date and compared on its date part.
- Dictionary labels, context labels and action labels are translation keys.
- `contexts` on a dictionary field defaults to `[GLOBAL]`, which means every context (an empty list had the same effect); an unknown context value is refused with an explicit message.
- Cart discount amounts are computed by a single service shared by the cart listener, the API addon and the theme hook.

### Removed
- Smarty templates, plugin and vendored react-querybuilder build of the Thelia 2 line.
- The `/query_builder/products/{hookCode}` Symfony route, replaced by the API Platform resource.
- The `product.top` and `product.bottom` `BaseHook` front hooks, replaced by the theme hook implementation.

[2.5.0]: https://github.com/thelia-modules/QueryBuilder/releases/tag/2.5.0
[2.4.0]: https://github.com/thelia-modules/QueryBuilder/releases/tag/2.4.0
[2.3.0]: https://github.com/thelia-modules/QueryBuilder/releases/tag/2.3.0
[2.2.0]: https://github.com/thelia-modules/QueryBuilder/releases/tag/2.2.0
[2.1.1]: https://github.com/thelia-modules/QueryBuilder/releases/tag/2.1.1
[2.1.0]: https://github.com/thelia-modules/QueryBuilder/releases/tag/2.1.0
[2.0.1]: https://github.com/thelia-modules/QueryBuilder/releases/tag/2.0.1
[2.0.0]: https://github.com/thelia-modules/QueryBuilder/releases/tag/2.0.0
