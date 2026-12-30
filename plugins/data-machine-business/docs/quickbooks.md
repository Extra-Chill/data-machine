# QuickBooks Online (read only)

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

The Intuit accounting scope includes write permission, but this integration only sends allowlisted GET requests to the accounting API and never follows redirects. Access tokens refresh on demand. If the connection expires from inactivity or is revoked in Intuit, repeat consent for that company.

Intuit references: [OAuth and `realmId`](https://developer.intuit.com/quickbooks-online/docs/develop/authentication-and-authorization/oauth-2.0), [token rotation FAQ](https://developer.intuit.com/quickbooks-online/docs/develop/authentication-and-authorization/faq), [REST paths and hosts](https://developer.intuit.com/quickbooks-online/docs/learn/rest-api-features), [queries](https://developer.intuit.com/quickbooks-online/docs/learn/explore-the-quickbooks-online-api/data-queries), and [reports](https://developer.intuit.com/quickbooks-online/docs/workflows/run-reports).
