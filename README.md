# QueryBuilder

Rule engine for Thelia 3. A merchant composes a condition tree in the back-office, the module compiles it to parameterized SQL on the server and runs the actions bound to the rule: a product list at a theme hook point, a discount on the cart lines, a discount on the cart total or free shipping. A JSON API serves decoupled fronts.

Only the fields of a data dictionary and a closed list of operators are accepted, and every value is bound: no SQL comes from the stored JSON. Any active module can extend the dictionary with its own fields, joins and hook points.

## Compatibility

- Thelia 3.4 or later (`thelia/core` ^3.4), Flexy front theme, default-twig back-office. Shops on Thelia 3.2 or 3.3 stay on 2.2.0
- PHP 8.3+
- `openstudio/query-builder-bundle` ^1.2 (the back-office editor)

Thelia 2 shops use the 1.x line, maintained on the [`thelia2`](https://github.com/thelia-modules/QueryBuilder/tree/thelia2) branch.

## Installation

```bash
composer require thelia/query-builder-module
php Thelia module:activate QueryBuilder
php bin/console cache:clear
```

Symfony Flex registers the bundle in `config/bundles.php`. If the condition editor stays empty in the back-office, check that the file contains `OpenStudio\QueryBuilderBundle\OpenStudioQueryBuilderBundle::class => ['all' => true]`.

The activation creates the tables `query_builder_rule`, `query_builder_action`, `query_builder_suggestion` and `query_builder_cart_discount`, and adds a "Query Builder" entry to the Tools menu.

## Concepts

| Concept | Where | What it is |
|---|---|---|
| Rule | table `query_builder_rule` | A context (PRODUCT, CART...), the hook codes it is bound to, an optional condition tree (empty means always), an activation flag |
| Action | table `query_builder_action` | Attached to a rule: a code mapped to a PHP class, a type (`display`, `action`, `filter`), its own tree selecting the products it works on, JSON parameters |
| Context | enum `QueryBuilder\Enum\Context` | GLOBAL, CATEGORY, BRAND, PRODUCT, CART, ORDER, CUSTOMER. Filters the hooks, fields and actions offered to a rule |
| Field, join | YAML dictionary | The fields offered in the editor and the join graph used to compile them |
| Hook | YAML dictionary | A `theme_hook()` point of the front theme, or a virtual code served through the API only |

A rule runs when one of its hooks is called and its condition tree matches the current visit (the product being displayed, the products of the cart, the customer...). It then runs its active actions in order.

## Back-office

The screens live under `/admin/query_builder`: the list of rules, a rule screen in three steps (identification, context and hooks, conditions) followed by its actions, and an action screen with the parameters of the selected action code.

The screens and the Tools menu entry follow the right granted on the module itself (Configuration > Administrators > Profiles, module rights): an administrator whose profile has no view right on QueryBuilder gets no menu entry and a 403 on every screen. Reading requires the view right, saving the create or update right, deleting the delete right. No other resource is required, in particular not the "Modules" resource, which guards the module management screens.

The condition editor is the `QueryBuilderType` form type of the bundle, configured with the `native` processor: the stored tree is the react-querybuilder structure (`combinator`, `not`, `rules` with `field`, `operator`, `value`), without the ids the editor keeps for itself. The fields offered depend on the context of the rule and on the editor (the trigger conditions of the rule, or the product selection of an action); changing the context drops the conditions on fields the new context does not offer. Field labels are prefixed with their group (the part of the field code before the first underscore, translated), so the alphabetical list gathers the product, cart, customer and context fields. A readable summary of the tree is shown above the editor; on the rule screen the same reading of each action selection opens in a popover from the (i) mark after the action name.

The form type checks every submitted tree against the declared fields and per-field operators; the module then checks the fields against the context of the rule and the editor they were posted from (`SqlBuilder::validateTree()`). A tree naming a field or an operator outside the dictionary is refused at save time and at run time.

### JavaScript build

The editor script (React, react-querybuilder, the Stimulus controller of the bundle and the three controllers of the module) is built with webpack from `Resources/` into `templates/backOffice/default-twig/assets/dist/`, which is committed and served by the Thelia asset resolver on the rule and action screens only (never on the rule list). To rebuild it:

```bash
cd Resources
npm install
npm run build
```

The bundle controller is read from `vendor/openstudio/query-builder-bundle/assets`, four levels up from `Resources/` when the module sits in `local/modules/QueryBuilder`. Set `QUERY_BUILDER_BUNDLE_ASSETS` to that directory otherwise.

## Data dictionary

The base dictionary is `Config/query_builder.yml`; its header documents the full syntax. Every active module may ship its own `Config/query_builder.yml`, merged over the base one in module position order: joins and fields are replaced by code, hooks are merged by code (the last module wins on the label), the `disabled` list removes base fields.

Two kinds of fields:

- `field: table.column`: the joins from `product` to the table are added automatically from the `joins` graph. A join flagged `multivalued` (one product, several rows) compiles its comparisons to `EXISTS` or `NOT EXISTS` subqueries, so that `notIn` or `!=` exclude the whole product instead of matching another joined row.
- `expression: <SQL>`: a self-contained SQL expression, subqueries allowed, which may reference runtime placeholders.

The negative operators (`!=`, `notIn`, `doesNotContain`, `notBetween`) on a single-valued field keep the rows without a value: they compile to `(field IS NULL OR field NOT IN (...))`, because in SQL `NULL NOT IN (...)` is unknown and would silently drop the products (or the customers, through a correlated expression) whose value is missing. Add a `notNull` condition to exclude the missing values explicitly. The guarantee holds for a column of `product` or a correlated `expression`: a field reached through an INNER join whose row does not exist for every product (the brand title of a product without a brand) has left the result set before the `WHERE`. Multivalued fields compile their negations to `NOT EXISTS` and are not concerned.

Runtime placeholders: `:customer_id`, `:cart_id`, `:cart_product_ids`, `:product_id` (bound to 0 outside a product page, so "is the current product = false" lets everything through), `:order_id`, `:category_id`, `:brand_id`, `:locale`, `:cart_total` (products total of the cart, taxes included) and `:delivery_country_id`, plus the ones provided by the project through `RuntimeParameterProviderInterface`. A placeholder without a value in the current visit (an anonymous visitor on a rule that needs `:customer_id`, for instance) makes the rule skip with a logged warning, and the page renders anyway.

An expression may contain the `:value` token: the value entered in the editor is then expanded inside the expression, one placeholder per item, and the field must restrict its `operators` to `in` and `notIn`, which only set the polarity, or to `=` and `!=`, compiled as a one-item `in` and `notIn`. The "list of values" pick of a field with a `values_query` is stored as `=`, so such a field needs no more than `[in, notIn]` for the pick to compile.

Field types: `text`, `number`, `date`, `datetime` (entered as a date, compared on `DATE()`), `boolean`. A field may declare `values_query` (a `value` column, an optional `label` column, `:locale` allowed): the editor then offers a "list of values" select next to the free operators, and a multiselect for `in` and `notIn`, stored as an array. Beyond 1000 rows or on SQL error the field falls back to the free input. Labels of fields and hooks are translation keys of the `querybuilder` domain.

A field declares the contexts it is offered in with `contexts`, a list of `QueryBuilder\Enum\Context` values; `GLOBAL`, the default, means every context, and a `GLOBAL` rule itself only sees `GLOBAL` fields. Restrict a field to the contexts where its placeholder is filled: `:product_id` to `PRODUCT`, `:category_id` to `CATEGORY`, `:brand_id` to `BRAND`, `:order_id` to `ORDER`. The cart and the customer come from the session in every context, so their fields stay `GLOBAL` (a `PRODUCT` rule can select the products sharing a brand with the cart). A field also declares the editors it is offered in with `usage`, a list among `rule` (trigger conditions) and `action` (product selection), both by default: a field comparing the selected product to the object of the context is always true in the rule editor and belongs to `[action]`, a field reading the object itself (`:category_id` in a list) selects all or nothing in the action editor and belongs to `[rule]`.

A field reading a placeholder without a value in the current visit (`:customer_id` for a visitor, `:category_id` outside a category page) is never evaluated to "false": the rule or the action skips, as described above. Dynamic expressions comparing the product to the object of the context are written as `EXISTS (...)`, which always yields 0 or 1: with `:product_id` bound to 0 outside a product page, a scalar subquery such as `(SELECT brand_id FROM product WHERE id = 0)` yields `NULL` and "= false" would let nothing through instead of everything.

Fields shipped, by group:

- `product`: reference, title, visibility, category, category title, brand, brand id, main category, price, creation date, in the cart, current product, flagged as new, on catalog promotion, in stock.
- `cart` (every context): number of lines and items, quantity of the product, contains a brand or a category, contains a promotional line, same brand or shared category with a cart product, accessory of a cart product, products total; `delivery`: country.
- `customer` (every context, skipped for a visitor): reseller, discount rate, seniority, number of orders, days since the last order, newsletter subscriber, product bought in the last three months or ever, brand or category already bought.
- `context`, restricted to their context and editor: same brand, shared category, same main category, accessory, same template and same feature value as the context product, product already in the cart (`PRODUCT`, action editor); context category and its parent (`CATEGORY`, rule editor), product of the context category or of its sub-tree (`CATEGORY`, action editor, recursive CTE: MySQL 8.0+ or MariaDB 10.2+); context brand (`BRAND`, rule editor), product of the context brand (`BRAND`, action editor).

Hook points shipped, per context (the `theme_hook()` codes of Flexy): `home.top` and `home.bottom` (GLOBAL), `category.top` and `category.bottom`, `brand.top` and `brand.bottom`, `product.top`, `product.details.bottom` and `product.bottom`, `cart.top` and `cart.bottom`, `account.top` and `account.bottom` (CUSTOMER). A GLOBAL rule can be bound to any declared hook. Declare a hook only when a theme calls it, or when a front consumes it through the API.

## Front

The module implements `Thelia\Core\Hook\Theme\ThemeHookInterface` for every hook code of the dictionary: a `theme_hook('product.top', {product: product})` call in the theme runs the rules bound to `product.top` for the current visit and renders one product list per display action. The theme passes the resource it displays (product, category, brand); its id feeds the runtime context.

The product list is rendered with `templates/frontOffice/default/QueryBuilder/product-list.html.twig`, which relies on the Flexy component `Layouts:CrossSelling:Base` (products fetched by the theme, picked order kept). A theme overrides it by shipping `templates/frontOffice/<theme>/modules/QueryBuilder/product-list.html.twig`; the variables are `hook`, `rule_name`, `action_name`, `action_description` (the description of the action, `null` when empty, a free label for the front) and `product_ids`.

The cart discount granted by a rule is shown on the checkout pages by `cart-discount.html.twig` (same override path), once per request, on the `checkout.top` and `cart.bottom` points.

A product discount shows up wherever the theme prices a product, without any template work: the module answers the catalog price contract of the core (`Thelia\Domain\Pricing\CatalogPriceResolverInterface`, see ApplyDiscount below), which every reader of a price goes through, so the theme renders its usual struck original price and discounted price on the product page, in the listings, in the cross-selling strips, in the search and in the cart. The label of the discount is shown in the `cart-discount.html.twig` fragment above, which lists the labelled product discounts charged on the cart lines with the products they apply to; the product page shows the discounted price only.

For a custom rendering, the Twig function returns the same structure as the API:

```twig
{% set recommendations = query_builder_products('cart.recommendations', { product_id: product.id }) %}
{% for productId in recommendations.product_ids %}...{% endfor %}
```

Optional parameters: `product_id`, `order_id`, `category_id`, `brand_id`. On error the lists are empty and the error is logged.

## API

`GET /api/front/query_builder/products/{hookCode}` runs the display rules of a hook code for the current visit (session customer and cart) and returns:

| Field | Content |
|---|---|
| `hookCode` | The hook code |
| `productIds` | Unique product ids selected by the display actions, in selection order |
| `offers` | Discount offers keyed by product id (`rate`, `label`, `cumulative`) |
| `actions` | One entry per executed display action (`rule`, `action`, `description`, `product_ids`, `offers`) |
| `products` | The selected products as front `Product` resources, in the same order |

Query parameters: `product_id`, `category_id`, `brand_id`, `order_id`. A hook code the dictionary does not declare answers 404. Several rules bound to the same hook share one slot, capped by the highest action limit.

Two addons complete the core resources on the front: `QueryBuilderCartDiscount` on the cart (`rate`, `label`, `amount`, `freeShipping`) and `QueryBuilderProductOffer` on the products (`rate`, `label`, `cumulative`).

## Actions

### DisplayProductsList

Selects the products matching the action tree, `limit` at most (default 3). A product never appears in its own recommendations.

With `persist_days`, the selection becomes sticky for an identified customer: the products shown are served again for N times 24 hours or until purchased, and only the freed slots are refilled, products never suggested first, then the oldest cycles. A product bought ends its cycle (`ORDER_PAY`). Saving an action whose tree changed expires its running cycles; saving only its parameters does not. An anonymous visitor gets the stateless selection.

### ApplyDiscount

Parameters: `discount_rate` (percentage, required), `discount_label`, `discount_cumulative`, and the optional `limit` and `persist_days` of a sticky selection (an anonymous visitor then gets no discount at all).

The discount is served through the catalog price contract of the core, introduced by Thelia 3.2 for its catalog price rules: the module decorates `Thelia\Domain\Pricing\CatalogPriceResolverInterface` (`DiscountCatalogPriceResolver`) and prices, for the visitor the core names and the cart of the session, the sale elements of the products a discount rule selects; every other sale element keeps the answer of the core. The core then does what it does for its own rules: it substitutes the price for the promo price in the product loops, on the product page, on the front product resources and in the cart lines it settles at every cart change, sign-in and currency change, applies the customer discount and the tax on top, and freezes the line price on the order. The price announced is the price charged, and when the rule stops applying the line goes back to the catalog prices at the next cart refresh.

A non-stackable rule (default) replaces the promotion the visitor would otherwise see, catalog promotion or catalog price rule of the core, only when it is better; a stackable rule applies on top of it. The core asks nothing of the price resolvers while no rule runs: the module also decorates `Thelia\Domain\Pricing\PricingActivityChecker` to declare a running discount rule as a public, visitor-dependent pricing, which makes the core ask and takes the shared API cache of the front product collections out of the way while one runs. The price orders and `min_price` / `max_price` filters of the product loop read the stored prices of the core rules only: they do not see the module discounts, as they do not see the core prices reserved to named customers.

The tree of a discount action is evaluated on every surface, cart events included. Conditions that describe a recommendation ("product in the cart = false") cancel the discount as soon as the product enters the cart: keep the tree of a discount on stable criteria (brand, category, visibility). "Product bought by the customer in the last 3 months" counts the completed orders only (status neither not paid nor canceled): the order being created, still unpaid, does not cancel the discount.

The rules are evaluated without a current product on every surface (the core asks for a batch of sale elements, not for a page): a discount rule whose conditions name the context product (`PRODUCT` context) does not price the catalog. The `QueryBuilderProductOffer` addon still exposes the rate and label on the front product resource for a decoupled front. The label is displayed in the cart discount fragment of the checkout pages (see Front).

### ApplyCartDiscount

Parameters: `cart_discount_rate` (percentage of the cart products total, taxes included, shipping excluded) and `cart_discount_free_shipping`. The tree of the action is ignored: the eligibility is the rule tree. When several rules apply, the best rate wins and the shipping is free as soon as one rule offers it.

The amount goes through the core discount channel (`cart.discount`, then the order), without the coupon machinery: a coupon and a rule discount coexist and their amounts add up. The core prices the coupons again and writes the column on every cart change, checkout selection (delivery module, addresses), sign-in, repricing of the lines and right before the order is created (`ORDER_PAY`, priority 200); the module adds its amount right after it on each of these points (priority 1, and 150 on `ORDER_PAY`, before the order is created at 128). The core also prices the coupons outside any event: the checkout summary of the Flexy theme asks for it on a new session, or when the VAT exemption of the cart changes (`Coupon::reconcileWithVatExemption()`). The module hears the save of the cart itself (`propel.pre.update.cart`): when the value on its way to the database is the coupons as the core prices them, it puts its amount in that value, for the cart of the session only; a request without a session (an API call, a command) is left alone, as it is on the points above.

What the module wrote last is kept with the cart, in the table `query_builder_cart_discount` (one row per cart, deleted with it), so that the amount is added once, neither twice by nested cart events nor by a later request on a point where the core left the column as it was, and it is taken back when the rule no longer applies. The row is dropped as soon as something else writes another value in the column. When the column still holds the total written last, the module prices the coupons of the core: coupons worth exactly that total are the coupons alone, and they get the rule amount. A discount the module did not write (another module, a coupon) is left as it is.

A cart priced by 2.3.0 or 2.4.0 has no row, since those versions kept what they wrote in the session. When its column holds exactly the amount of the rule and the coupons of the core do not account for it, the column is taken as written by the module and the amount is not added a second time.

On Thelia 3.5, the core prices no coupon on the cart of a quote nor on a cart rebuilt from an accepted approval request: their discount was agreed before the order. A rule adds nothing to such a cart and takes nothing back, and neither the theme nor the API announces its discount. The postage of the cart of a quote is left as agreed too; a rule can still offer the shipping of an approved cart, as a coupon of the core can.

A visitor whose session expired and whose cart came back from its cookie is handled like any other: the row outlives the session, and the cart page shows the rule discount from its first display. On the points where the core may leave the column as it was (`ORDER_PAY`, the VAT number check), a rate changed meanwhile replaces the old amount, a rule turned off takes its amount back, and a discount another module wrote is kept whatever its size.

A module that writes its own amount in `cart.discount` outside any event (a customer credit, a gift card) is left as it wrote. Nothing tells an amount written on top of the coupons from one written on top of what the column held, and adding the rule amount in such a write counted it twice once that module took its amount back. When that amount replaced the column (the coupons and its own amount), the cart carries it without the rule discount until the next cart change, checkout selection or the payment, where the rule amount is added back.

Known limits, which the values alone cannot settle:

- A module that adds its amount on top of what the column holds, or takes an amount off it, on a cart that carries the rule amount, is read as having rewritten the column, and the rule amount is added once more on the next point where the core leaves the column as it was. When a coupon can explain the discount (a code typed in, an automatic promotion declared in the shop), the core prices the coupons again on every point and the gap ends there. Without any, that next point may be the payment: the order is then created with the rule amount counted twice.
- A module that writes exactly the total the module wrote last (a credit worth the rule amount, on a cart without coupon) is read as an untouched column: the rule amount is not added to it.
- On a cart without a row, an amount another module wrote that comes to the rule amount to the cent is read like the amount of a cart priced by 2.3.0 or 2.4.0: the rule amount is not added, and that amount is taken back when the rule no longer applies.
- A cart priced by 2.3.0 or 2.4.0 is not recognised when its rule amount changed since (a rate edited in the back office) or when its column also holds the amount of another module. The upgrade notes of 2.5.0 in the changelog say when its rule amount is then counted twice.

Free shipping follows the coupon path of the core: the cart postage is cleared on `CART_SET_POSTAGE` (priority 133) and the postage estimator of the core is told the shipping is free. The delivery options listed on the delivery step (`MODULE_DELIVERY_GET_OPTIONS`) are priced by each delivery module; once the modules have answered (priority -128) the module sets their price to zero so the option cards announce the free delivery the summary shows. The legacy `ORDER_SET_POSTAGE` point is kept for a front still going through the order session.

## Extension points

- `QueryBuilder\Query\QueryScopeInterface`: restricts every product query (the catalog of the logged in customer, for instance).
- `QueryBuilder\Query\RuntimeParameterProviderInterface`: exposes project placeholders to the expressions (`:customer_typology_id`...).
- `QueryBuilder\Action\ActionInterface`: a new predefined action, offered in the editor.
- `QueryBuilder\Event\QueryBuilderRulesChangedEvent`: dispatched after any back-office change of a rule or an action, for the caches that embed rule results.
- A `Config/query_builder.yml` in any active module, see the dictionary above.

The implementations are autoconfigured through their interface.

## Translations

Two domains: `querybuilder` for the labels translated in PHP (contexts, actions, dictionary labels, editor wording, front fragments), in `I18n/<locale>.php`, and `querybuilder.bo.default-twig` for the back-office screens, in `I18n/backOffice/default-twig/<locale>.php`. English and French are shipped.

## Debug commands

```bash
php Thelia querybuilder:dictionary [CONTEXT] [--usage=rule|action]
php Thelia querybuilder:compile '{"combinator":"and","rules":[{"field":"product_ref","operator":"=","value":"ABC"}]}' --customer=42 --cart-total=120 --delivery-country=64 --execute
php Thelia querybuilder:compile '{"combinator":"and","rules":[{"field":"context_product_same_brand","operator":"=","value":true}]}' --product=123 --cart=7 --category=3 --brand=2 --order=15 --execute
php Thelia querybuilder:run product.top --customer=42 --product=123
```

`querybuilder:compile` prints the SQL and its parameters; `--execute` also runs it. The tree is the stored react-querybuilder structure.

## Tests

From the root of a shop where the module is installed:

```bash
php -d auto_prepend_file=./bootstrap.php vendor/bin/phpunit -c vendor/thelia/modules/QueryBuilder/phpunit.xml.dist --testsuite unit

php bin/test-prepare
php Thelia module:activate QueryBuilder
php -d auto_prepend_file=./bootstrap.php vendor/bin/phpunit -c vendor/thelia/modules/QueryBuilder/phpunit.xml.dist --testsuite integration
```

`-d auto_prepend_file=./bootstrap.php` is what makes the kernel boot on the right paths. The PHPUnit entry script requires the Composer autoloader before it reads any configuration, and the autoloader pulls in `vendor/thelia/core/bootstrap.php`, which derives `THELIA_ROOT` from its own location under `vendor/`. The shop root `bootstrap.php` holds the real path constants and only wins by running first, which no PHPUnit bootstrap file can do. Without it the kernel looks for the core Propel schema under `vendor/thelia/vendor/thelia/config/` and the integration suite errors out; the test bootstrap detects the case and prints the command to use.

The unit suite also runs from the module checkout alone, once its dev dependencies are installed (`thelia/core`, the bundle, PHPUnit):

```bash
composer install
php vendor/bin/phpunit -c phpunit.xml.dist --testsuite unit
```

`THELIA_VENDOR_AUTOLOAD=/path/to/vendor/autoload.php` points the test bootstrap at another vendor. A checkout linked into a shop by symlink (Composer `path` repository) needs it set to the shop vendor for the integration suite, otherwise its own vendor is picked. When the vendor belongs to a shop, the bootstrap also loads the shop `bootstrap.php` (Thelia path constants) and `.env` before booting the kernel, and bridges the `DATABASE_*` variables from `.env.local` when nothing else defines them.

`.github/workflows/ci.yml` installs a fresh `thelia/thelia-project` shop, requires the module from the checkout and runs both suites.

## Author

Samuel Diakité – OpenStudio ([openstudio-sdiakite](https://github.com/openstudio-sdiakite), <sdiakite@openstudio.fr>)

## License

GPL-3.0-or-later, see [LICENSE](LICENSE).
