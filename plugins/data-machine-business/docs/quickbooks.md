# QuickBooks Online

1. Create an Intuit Developer app with **QuickBooks Online Accounting** access. Register your site's exact redirect URI, `https://<wordpress-site>/datamachine-auth/quickbooks/`, in the app's Development or Production settings.
2. Configure the matching keys and environment in Data Machine's auth settings, or run `wp datamachine auth config quickbooks --environment=sandbox --client-id=<id> --client-secret=<secret>`. Use `production` with Production keys. The environment and client ID must match those used to connect a company; reconnect after changing them.
3. Run `wp datamachine auth connect quickbooks` and open the consent URL in a browser signed in to WordPress as a site administrator. Choose a company in Intuit. Repeat for each company. Each connection is stored separately under its Intuit company ID (`realmId`); keep that ID as a string when calling an ability.
4. With Data Machine settings-management permission, run `datamachine/quickbooks-grant` with `{"company":"12345","agent_id":7,"grant":true}`. Use `"grant":false` to revoke. An agent needs an explicit grant for each company, even if its owner is an administrator. There is no default company.

Call `datamachine/quickbooks-companies` with no input (REST route: `/wp-json/wp-abilities/v1/abilities/datamachine/quickbooks-companies/run`) to find the company ID for a read. It returns a `companies` array with `company` (the ID string), `name`, and `environment` for each connected company the caller can read. Administrators see all companies matching the current QuickBooks configuration, with `agent_ids` for each company; agents see only their granted companies and do not receive grant lists. Listing uses stored data only and returns no credentials.

QuickBooks supplies the name when you connect. If that lookup fails, the connection still succeeds and the list shows the company ID as its name until a successful `company_info` read fills it in. Reconnecting with the same client ID and environment preserves existing grants.

Call `datamachine/quickbooks-read` through the WordPress Abilities API (REST route: `/wp-json/wp-abilities/v1/abilities/datamachine/quickbooks-read/run`) or as an agent ability. Example inputs:

| Read | Input |
| --- | --- |
| Company details | `{"company":"12345","action":"company_info"}` |
| Accounts, customers, vendors, invoices or transactions | `{"company":"12345","action":"query","entity":"Invoice","start_position":1,"limit":100}` (use `Account`, `Customer`, `Vendor`, or a transaction entity such as `Purchase`, `Deposit`, or `Payment`) |
| One entity | `{"company":"12345","action":"entity","entity":"Invoice","id":"42"}` |
| Report | `{"company":"12345","action":"report","report":"ProfitAndLoss","start_date":"2026-01-01","end_date":"2026-03-31"}` (also `BalanceSheet`, `GeneralLedger`, and `TransactionList`) |
| Uncategorized transactions | `{"company":"12345","action":"uncategorized_transactions","start_date":"2026-01-01","end_date":"2026-03-31"}` |

The uncategorized view returns posted ledger entries in the standard English-named **Uncategorized Income**, **Uncategorized Expense**, and **Uncategorized Asset** accounts. It does not include unposted bank-feed items awaiting review, or discover renamed/localized accounts. Keep report date ranges short; Intuit recommends no more than six months.

The read ability only sends allowlisted GET requests. Accounting API requests do not follow redirects. Access tokens refresh on demand. If the connection expires from inactivity or is revoked in Intuit, repeat consent for that company.

## Propose and approve entries

The Intuit accounting scope already permits writes; there is no separate Intuit consent step. An agent with access to a company can propose entries for it; nothing is posted until an administrator approves. To keep an agent read-only, deny it `datamachine/quickbooks-propose-entries` in its tool policy.

An agent calls `datamachine/quickbooks-propose-entries` with one `company` ID and an `entries` array of up to 10 items. For example:

```json
{
  "company": "12345",
  "entries": [
    {
      "type": "journal",
      "date": "2026-03-01",
      "memo": "March accrual",
      "lines": [
        {"account_id": "20", "amount_cents": 2500, "side": "Debit"},
        {"account_id": "30", "amount_cents": 2500, "side": "Credit"}
      ]
    }
  ]
}
```

Journal entries use the company's home currency and must balance in integer cents, with 2–20 lines. An optional line `memo` overrides the journal memo on that line. For recategorization, read a posted `Purchase`, `Bill`, or `Deposit` first. Use `type: "recategorize"`, the `entity` name and `id`, `sync_token` from `SyncToken`, `date` from `TxnDate`, `memo` from `PrivateNote` (or an empty string if absent), and the full `Line` array as `lines` (at most 20). Supply the line's `Id` as `line_id` and the replacement `account_id`. Only an existing account-based expense line or deposit line can be recategorized, once per transaction per batch. This cannot reclassify inventory items, change the funding or destination account, or act on unposted bank-feed items.

An agent with `use_tools` and a grant for the connected company, or a signed-in site administrator acting without an agent, can propose entries. Proposing does not post to QuickBooks. It reads the account names, and refuses an account that is missing or inactive. The pending action lists the company, dates, accounts by name, amounts, memos, totals, and the account changes before and after. A signed-in site administrator accepts or rejects it using `agents/resolve-pending-action`. Agents cannot approve their own proposals. Approval checks that the connection still matches and, for agent proposals, that the agent still has access, reads the current book-closing date, and skips dates on or before it. A recategorization is refused if the transaction no longer matches the submitted snapshot. Otherwise the whole current transaction is sent back with only the approved account changed and its original `SyncToken`, so Intuit can reject a concurrent change.

Items post independently, not as an all-or-nothing transaction. The approval result lists `posted` and `failed` items by zero-based batch index, with QuickBooks IDs where known and `approved_by` identifying the administrator. Repeat approval does not post again. After an ambiguous write response, the integration retries once with the same body and QuickBooks `requestid`. If the outcome is still unknown, check QuickBooks before proposing that item again; a new proposal is a new action, not a retry.

Intuit references: [OAuth and `realmId`](https://developer.intuit.com/app/developer/qbo/docs/develop/authentication-and-authorization/oauth-2.0), [token rotation FAQ](https://developer.intuit.com/app/developer/qbo/docs/develop/authentication-and-authorization/faq), [REST paths, hosts and request IDs](https://developer.intuit.com/app/developer/qbo/docs/learn/rest-api-features), [queries](https://developer.intuit.com/app/developer/qbo/docs/learn/explore-the-quickbooks-online-api/data-queries), [reports](https://developer.intuit.com/app/developer/qbo/docs/workflows/run-reports), and the accounting API references for [Preferences](https://developer.intuit.com/app/developer/qbo/docs/api/accounting/all-entities/preferences), [JournalEntry](https://developer.intuit.com/app/developer/qbo/docs/api/accounting/all-entities/journalentry), [Purchase](https://developer.intuit.com/app/developer/qbo/docs/api/accounting/all-entities/purchase), [Bill](https://developer.intuit.com/app/developer/qbo/docs/api/accounting/all-entities/bill), and [Deposit](https://developer.intuit.com/app/developer/qbo/docs/api/accounting/all-entities/deposit).
