<!-- Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org -->

# Offline restore with TOTP recovery codes

A database snapshot can contain recovery codes that were spent or replaced after the backup. Revoke every restored recovery-code set before allowing sign-in. This procedure applies to installations with the core TOTP recovery tables.

Web TOTP is enabled by default. To set it explicitly, pass `SYSPASS_TOTP_ENABLED=1` in the Web PHP process environment. Use the same setting on every Web node and restart the Web PHP workers after changing it. If deploying this change over a build with the same version, clear the compiled Web DI cache once during deployment. The values `0`, `false`, `off`, and `no` disable the Web TOTP feature, ignoring case and surrounding whitespace. An unset, blank, or unrecognized value keeps it enabled.

Disabling the feature suspends sign-in challenges and enforcement of the site-wide mandatory policy for users without a pending administrator reset. It also disables self-service authenticator management. Stored enrollments, recovery codes, and policy settings are retained. Keep Web TOTP enabled throughout the restore handoff.

1. **Close general access externally.** Put the deployment's load balancers, proxies and direct node routes under an operator-controlled deny gate. Include Web login, API traffic and any alternate ingress on every node. Keep the gate and authority to reopen in infrastructure outside the restored installation. Disable automatic reopening, failover and restarts that could introduce a writer. Assign one operator to own the restore and record its progress outside the backup.
2. **Drain all writers.** Stop new jobs, scheduled tasks, workers, other CLI commands and external integrations that write to the database or session stores. Wait for in-flight requests and transactions to finish, or terminate them and confirm rollback. Stop the drained application processes and verify that no other nodes, database clients or replication paths can write to the restore target. Allow only the designated restore operator and the connections needed for this procedure. A maintenance flag or application lock alone cannot establish quiescence.
3. **Invalidate pre-restore sessions and proof.** After draining requests, retire all session state for this installation on every node, including local stores, shared stores and replicas. Delete the installation's records or use a fresh isolated namespace that cannot resolve old session IDs. Include pending authentication and recovery proof, and exclude any session payloads from the restored files or database from the live session backend. Keep old namespaces inaccessible to workers and ensure that restarts or failover cannot bring them back. Cookie removal and waiting for expiry cannot substitute for server-side invalidation.
   In disposable option 3 UAT, discard each node's volatile pending-key store when stopping it and attach a fresh store before serving login again. Check that a pre-restore pending session cannot complete even when its separate browser credential is supplied.
4. **Restore the matching backup.** Restore the database, configuration and encryption keys from the same recovery point using the matching application version. Verify that every node will use this database, configuration, key material and the fresh session store. Refresh cached configuration before restarting any worker. Keep all general traffic and other writers excluded. If another copy of the snapshot is imported, repeat session invalidation and revocation for that restore.
5. **Revoke and verify.** From an authorized server CLI on the restored installation, run the following commands in order.

   ```sh
   php cli.php sp:totp:revoke-restored-codes --offline
   php cli.php sp:totp:revoke-restored-codes --offline --verify-only
   ```

   `--offline` acknowledges the external exclusion and session invalidation you established. Supply the restored installation's current master password at each hidden prompt. A password from before or after the backup is accepted only if it is current in the restored installation. Revocation commits both deletes together, including sets attached to inactive enrollments and disabled users. It preserves confirmed seeds, enrollment state and site policy. Verification checks both tables and must return exit status zero. Record successful verification against this restore in the external operator record.

   `--verify-only` leaves recovery sets and verifiers untouched. The CLI may initialize its request-lock coordination row or upgrade the master-password hash during authorization.

   Keep access closed on any failure, interruption or ambiguous exit. Correct the problem while the gate stays closed, rerun revocation and verify again. A retry after a committed delete is safe while there are no other writers. A missing or unreadable table is a failure.
6. **Hand off to restricted administrator sign-in.** With general ingress and other writers still excluded, expose a Web route only to the designated administrator through an operator-controlled HTTPS access path. Use a fresh browser session and verify that an enabled administrator completes primary authentication and the Web TOTP challenge. Confirm that both authenticated and pending pre-restore session IDs fail to resume. Keep the external gate closed if the deployed build lacks the Web TOTP challenge or the administrator completes only primary authentication. If no enabled administrator can sign in because their authenticator is unavailable, use the procedure below while the gate stays closed.
7. **Reopen under operator control.** After successful revocation verification, session invalidation and restricted administrator sign-in, release the external gate and restore normal workers and traffic. If any check fails or quiescence was lost during restore, keep general access closed and re-establish the prerequisites before retrying.

## Last-administrator recovery

Use this path after revocation verification, with the deployment still isolated and a build that supports restricted Web re-enrollment. Independently verify the designated administrator's identity and account through your organization's process. Record the restore and verification in the operator record. Keep identity documents and secrets out of the CLI and application audit.

After an unsuccessful restricted sign-in, close the restricted entry point and drain in-flight requests before running the reset. A failed TOTP check can recreate recovery-set metadata without issuing any codes. The reset can proceed with that metadata if revocation was already verified and isolation held. It refuses to proceed while any recovery verifier remains. The standalone `--verify-only` command still requires both tables to be empty. If revocation verification is missing, another write may have occurred, or the state is uncertain, re-establish exclusion and repeat revocation and verification before resetting. Keep general ingress closed throughout.

```sh
php cli.php sp:totp:reset-last-administrator --offline USER_ID
```

Supply the restored installation's current master password at the hidden prompt. Check the displayed stable User ID and login against the independently verified account. Record the displayed operation ID and case revision in the external operator record before confirming. Enter the confirmation only after confirming that no enabled application administrator can sign in because of TOTP. The reset and audit commit together. An account or enrollment change after inspection requires a fresh inspection and confirmation.

After an ambiguous exit, keep access closed and check whether the exact operation committed. Supply the restored master password again at the hidden prompt.

```sh
php cli.php sp:totp:reset-last-administrator --offline --operation=OPERATION_ID USER_ID
```

Successful verification confirms the recorded reset without changing the enrollment or adding another audit row. The application's event-log clear action preserves valid offline reset receipts so the operation ID remains verifiable after routine clearing. It removes ordinary events, Web administrator reset entries and malformed receipt rows. Resume restricted sign-in if the User is still pending enrollment. If verification fails, check the restore and target state before starting a fresh operation.

The administrator now signs in through the configured primary provider, scans the QR code and confirms a fresh authenticator code through the restricted HTTPS entry point. Supply any requested previous or master password on the primary sign-in form. Verify that the session is fully authenticated and the new recovery codes are shown once. Record successful administrator access before reopening. If enrollment is abandoned, start another fresh sign-in while general ingress remains closed.

Once administrator access is restored and Web recovery is enabled, open **Access Management → Users**. Find the independently verified User and confirm their login in the action prompt. For an active enrollment, use **Revoke recovery codes** to invalidate the User's codes while preserving their authenticator. Use **Reset authenticator** when the User has lost the authenticator and must re-enroll at sign-in. For an enabled User with no active authenticator (when the site-wide mandatory policy is off), use **Require authenticator** to require authenticator enrollment on their next sign-in and invalidate their existing Web sessions. All administrator actions are audited. If a concurrent authenticator reset for the acting administrator commits first, it advances their session generation. Their queued action is denied and they must sign in again.

Users manage their authenticator and generate replacement recovery codes under **User preferences → Security**. When a user has no authenticator enrollment, Security offers **Enable authenticator** over HTTPS after fresh current-password verification, followed by scanning the QR code in the authenticator app, live TOTP code confirmation, and one-time disclosure of ten recovery codes. When a user has a preserved inactive enrollment, Security instead offers **Activate authenticator**, which requires fresh current-password verification and proof of possession of a live code from the preserved authenticator (activating it without overwriting the seed and issuing ten fresh recovery codes); if the preserved device is lost, an application administrator must reset the authenticator from **Access Management → Users**. The recovery-code sign-in notice opens Security directly. Regeneration requires recent primary and second-factor verification within five minutes. Routine session ID rotation preserves open recovery forms while that proof is valid. Generating a new set immediately invalidates the previous set. Save the new codes when they appear, then choose **Back to Security**.

The reset or requirement action also invalidates that User's existing authenticated and pending Web sessions. They must sign in again and confirm a new authenticator. Clearing the enrollment requirement leaves the old sessions invalid.

### Disable an authenticator

When Web recovery is enabled and the site-wide mandatory TOTP policy is off, **User preferences → Security** offers **Disable authenticator** for an active enrollment. Select the required acknowledgement and choose **Disable authenticator**. If the session has eligible password and authenticator proof from the last five minutes, sysPass uses it. Otherwise, enter your sysPass or LDAP password and a current authenticator code in the prompt. After an unsuccessful attempt, check your password and wait for a new code if the current one has already been used. **Cancel** closes the prompt and leaves the enrollment unchanged. On success, sysPass removes the enrollment and recovery codes and ends every Web session for the user, including the current one. The next sign-in can complete with primary authentication alone.

The **Recovery codes** section offers **Regenerate recovery codes** when the current sign-in authorizes it. Choose **Regenerate codes** in the confirmation dialog to issue a fresh set and invalidate all previously issued codes. **Cancel** or Escape leaves the current set valid. Browsers without support for the application dialog use the browser confirmation prompt.

In **Access Management → Users → Security actions**, an application administrator can choose **Disable authenticator** for another enabled User with an active enrollment (when the site-wide mandatory policy is off). Verify the target's identity and confirm the action. If prompted, enter the acting administrator's own password and current authenticator code. The prompt shows the confirmed target login. Administrators use Security for their own enrollment, including the last enabled administrator. Disabling an enrollment leaves account status, roles, and the acting administrator's sessions intact when the target is another User. Use **Reset authenticator** when the User must enroll again at the next sign-in.

Disable requires verification of a sysPass or LDAP password and a live authenticator code. Users who signed in through the browser or used a recovery code can complete the inline prompt if they have both eligible credentials. The password must match the stored sysPass verifier. When LDAP is authoritative, the directory must accept it as well. Database password verification is available when LDAP is disabled or configured to allow database fallback, including for LDAP-marked accounts. If the directory password changed, complete an LDAP sign-in to synchronize the verifier before retrying. A change to the stored verifier or recovery revision invalidates existing proof and prompts for verification again. A pending forced password change prevents disable. Each inline confirmation expires after five minutes.

Both disable actions require HTTPS. The audit action `totp.disable` records the actor, target, authorization path and outcome. Enrollment removal, recovery-code invalidation, Web session generation and audit commit together. Existing authenticated and pending Web sessions fail their next generation check, and a request that has already passed this check may finish. API tokens and CLI access are outside the Web session revocation.

An inline password attempt uses the same client-address limit as password sign-in. If the limit has already been reached, verification returns immediately and leaves the credential prompt open. Wait before retrying.

A rejected or rolled-back action leaves the enrollment unchanged. After a lost response, refresh the target's status or consult the audit before retrying. Absent or inactive enrollments and enrollments awaiting reset completion are ineligible. A repeated request after a successful disable produces no second audit event.

### Installation-wide mandatory TOTP policy

Application administrators (`isAdminApp`) can enable or disable **Require two-factor authentication for all users** in **Configuration → General → Authentication** over HTTPS. The policy state is stored authoritatively in the database (`TotpPolicy`). Delegated `configGeneral` profiles cannot change this policy.

New installations start with an explicit optional policy row. If the policy row is missing or invalid after a restore, Web policy reads and authenticator disablement fail. Recover the policy from the matching database backup as part of the restore.

Changing the mandatory policy requires an active, confirmed authenticator enrollment without a pending reset for the acting administrator. Enabling also requires maintenance mode to be off (clearing maintenance mode in the same save is allowed). Enabling the policy atomically records the audit event (`totp.policy`), advances the global Web policy session generation so all existing authenticated and pending Web sessions are invalidated on their next request, invalidates the acting administrator's session, and redirects to sign-in. While the mandatory policy is active, unenrolled Web users are routed through mandatory authenticator enrollment at sign-in, users with a preserved inactive enrollment are challenged with their preserved authenticator (or must be reset by an administrator if the device is unavailable), and both self-service and administrator **Disable authenticator** actions are hidden in the UI and denied inside the `TotpPolicy`-locked disable transaction. See [ADR-0013](../adr/0013-integrate-totp-and-retire-plugins.md) and [ADR-0015](../adr/0015-commit-totp-enrollment-and-policy-with-audit.md) for the broader integration design.

#### Recovery if maintenance exit fails after policy commit

If the acting administrator cleared maintenance mode in the same save as enabling the mandatory policy, `TotpPolicy` commits before `config.xml` is saved and the maintenance lock is released. If persisting configuration or clearing the maintenance lock fails afterward, the policy remains enabled, the acting administrator's session is invalidated, and the application may remain in maintenance mode. To recover from the server without relaxing the mandatory TOTP policy:

1. Edit `app/config/config.xml` and set `<maintenance>0</maintenance>`.
2. Remove the maintenance lock file `app/config/.lock` if it is still present.
3. Remove the configuration cache file `app/cache/config.cache` if present so the next request reloads `app/config/config.xml`.
4. Sign in over HTTPS as an enrolled application administrator with primary credentials and your TOTP authenticator code, then verify **Configuration → General** reflects both mandatory TOTP enabled and maintenance mode disabled.
