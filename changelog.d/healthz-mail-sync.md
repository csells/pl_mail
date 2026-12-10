**`/healthz` now says when mail has stopped arriving.** A mailbox whose password stopped working
left the database, queue and workers green while every sync of it failed, so an uptime monitor
watching `/healthz` saw nothing wrong. The probe now carries a `mail_sync` verdict — `ok`,
`failing` or `unknown`, at the top level and in `checks` — that turns `failing` when an active
account has failed three syncs in a row, the same rule the account health page uses. It names no
mailbox, and the instance still answers 200 while it is serving.
