# Precise questionnaire inputs

The 23 existing questions retain their IDs and scopes. The shared inputs support whole numbers, decimal measurements to hundredths and exact clock minutes. Historical ranges and nonnumeric choices retain their meaning.

## Deployment sequence

1. Review the checks on this PR. Back up the production Llama Scout database.
2. Before deploying the new code, review and run `tools/migrations/20261209_precise_vehicle_capacity.sql` in the Llama Scout database, not the RIDB database. The candidate SELECTs show old 11 values and the linked imported count. The updates only replace old JSON string "11"; any old JSON number 11 requires individual provenance review. The source count is in `place_campsite_facts.max_vehicles`; recovery is limited to matched RIDB source identities with exact counts above 10. No exact source means the value stays 10+ as an explicit unresolved historical bucket. The final counts should both be zero. The script does not change immutable report history.
3. The previously exported MariaDB schema shows active Place distance, rule and clock projections are VARCHAR columns of sufficient width, including road gate hours VARCHAR(64). Site-only dimensions and capacities are persisted in the current/scoped JSON answer stores; imported Site measurements and counts already use decimal(8,2) and unsigned integer fields. No destructive type change to retired Place-level Site columns is needed. Confirm the live schema still matches before deployment.
4. Deploy the code after CI is green, then spot-check the actual native keyboards on iOS and Android, a non-hour time, an arbitrary decimal measurement and a group Site capacity. Resource weekly/fixed operating hours use a separate storage model and are unchanged here; laundry last-load time uses the shared picker.

The migration has not been executed on production by this PR.
