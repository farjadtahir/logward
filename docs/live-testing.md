# Live testing checklist

The automated tests use a fake HTTP client. Before a release, run these checks against real accounts. Record the date, the Logward version and the result next to each one.

## Azure Monitor Logs

1. Create the table, DCR and role assignment from the [Azure Monitor guide](destinations.md#azure-monitor-logs).
2. Point a channel at the `azure` destination with a client secret and log 10 records. Within a few minutes, query `LogwardLogs_CL | take 10` and confirm `TimeGenerated`, `Level`, `Message`, `Context` and `Extra` are filled.
3. Log a record with a `context` value over 64 KB and confirm it arrives truncated, not rejected.
4. Send 50,000 records in one process and confirm all arrive (`LogwardLogs_CL | count`).
5. Revoke the client secret, log a record, and confirm it lands in the fallback file with a 401 or token error in `error_log`.
6. Deploy to App Service with a managed identity, set `LOGWARD_AZURE_AUTH=managed_identity`, and repeat step 2.
7. Repeat step 6 on a VM or AKS node to cover IMDS.
8. Set `LOGWARD_ALLOWED_HOSTS` to a list that excludes the endpoint and confirm the channel refuses to start.

## Datadog

1. Point a channel at the `datadog` destination and log one record of each level. In Log Explorer, confirm status, service, host, source and tags are set, and the timestamp matches.
2. Send 10,000 records in one process and confirm the count in Datadog.
3. Use an invalid API key and confirm records land in the fallback file with a 403.
4. Switch `LOGWARD_DATADOG_SITE` to your second region, if you have one, and repeat step 1.

## Failure behaviour

1. Block outbound traffic to the destination (firewall or hosts file), log 1,000 records, and confirm: the request stays fast after the circuit opens, everything lands in the fallback file, and nothing is duplicated after traffic is restored.
2. With traffic restored, confirm deliveries resume within the cooldown period.
