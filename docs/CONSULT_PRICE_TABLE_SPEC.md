# Consultation price table per discount category

Status: **APPROVED 2026-12-03 and built.** Mock: `consult_price_table_mock.html`.

## Prices at a 2500 consultation fee

| Visit | No category | F25 | F50 / CHARITY 50 | F75 / CHARITY 75 | CHARITY 100 / FAMILY |
|---|---|---|---|---|---|
| Full | 2500 | 1800 | 1250 | 600 | 0 |
| 1st follow-up | 0 | 0 | 0 | 0 | 0 |
| Repeat follow-up | 1000 | 750 | 500 | 250 | 0 |
| Late follow-up | 1500 | 1000 | 750 | 350 | 0 |
| Other-doctor | 1000 | 1000 | 1000 | 600 | 0 |

Typed rows are needed only for F25, F75 and CHARITY 75; the rest follow from percentages.

## Settings only (no code)
Follow-up Pricing page: 1st 100, repeat 60, late 40, other-doctor 60. Windows unchanged (5 / 15 days).
These percentages apply to every doctor and fee.

## Data
New file `sql/add_category_consult_prices.sql`, run by hand **before** using the screen.

Table `category_consult_prices`, at most one row per category:
`category_id` (primary key), `base_fee`, `full_price`, `first_price`, `repeat_price`,
`late_price`, `other_price`, `updated_by_id`, `updated_at`.

No seed rows. Admin types the prices in.

## Rules
1. A row applies only when the consultation fee equals its `base_fee` and the category is active.
2. Otherwise the category percentage applies as it does today.
3. Other-doctor visit: charge the lower of the other-doctor rate and the category's price
   (table price if rule 1 applies, else fee less category percentage). The two never stack.
4. "Charge full fee" charges the category's full price, including on other-doctor visits.
5. The invoice stores the total discount: `(1 - price / fee) * 100`. At 2500 this is exact
   to 2 decimals for any whole rupee price.
6. `category_discount_amount` = price without the category minus price charged.
   `category_discount_pct` = the category's consultation percentage (unchanged meaning).
7. Each price must be a whole number from 0 to `base_fee`.
8. Missing table (SQL not run) = today's behaviour, no error.

## Code touched
- `config/billing.php`: one function that returns the final consultation quote.
- `patients.php`: the live quote (`revisit_quote`), the follow-up save, and the override preview
  all use that one function's result.
- `revisit_policy.php` (Follow-up Pricing): the "Category prices" card, one row per active category.

Not touched: admission, ER, procedure, lab and dental discounts; new-patient registration;
past invoices.

## Checks before push
- All 25 cells above, on screen and on the saved invoice.
- Override ticked, for each category.
- A doctor with a fee other than 2500 is priced by percentages.
- `discount_report.php` and the shift discount log match the invoice amounts.
