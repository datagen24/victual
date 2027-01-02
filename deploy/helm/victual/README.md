# Victual Helm chart

Start with [the deployment guide](../../README.md) and copy
[values.example.yaml](values.example.yaml) for your installation.
[values.yaml](values.yaml) lists the defaults.

## Enable MQTT state publication

Set `mqtt.databaseHost` to a direct PostgreSQL endpoint or a session-mode pool.
The default `mqtt.databasePort` is 5432. Provision the publisher role and password
before enabling `mqtt.enabled`. See [Configure the publisher database login](../../../docs/manual/operator/home-assistant-mqtt.md#configure-the-publisher-database-login)
for the four Secret sources, upgrade order and password rotation.

## Disable revoked workloads in Keycloak

Victual rejects a revoked service credential immediately. To disable the corresponding
Keycloak client as well, enable the optional `victual-workload-disabler` CronJob.
It runs once a minute and skips a run if the previous one is still active.

1. Follow [Disable revoked workloads](../../keycloak/README.md#disable-revoked-workloads)
   to configure the separate `victual-workload-disabler` client. Use Keycloak's fine-grained
   admin permissions to grant it view and manage access only to the workload clients you
   list below. Do not grant realm-wide roles.
2. Add the following values to your installation. Merge the OAuth settings with your existing
   settings. The job uses the same issuer and optional `OAUTH_DISCOVERY_URL` as the application.
   For each target, copy the client ID into `client_id`, the service account user's subject
   into `subject`, and Keycloak's internal client UUID into `id`. Each field must be unique
   across the targets.
3. Apply the values with Helm. Check `kubectl get jobs` in the release namespace for runs
   named `victual-workload-disabler-…`. If a job fails, inspect its logs. The next run
   retries the check.

```yaml
settings:
  OAUTH_ISSUER: https://id.example.com/realms/victual
  OAUTH_API_AUDIENCE: https://victual.example.com/api
workloadDisabler:
  enabled: true
  targets:
    - client_id: home-scanner
      subject: 3ffdcc12-84a9-4753-9b1a-a3f527531fd2
      id: e8e2b8c3-a97e-4c03-afd3-94d933a7e611
```

The chart creates a Kubernetes service account named `victual-workload-disabler` in the
release namespace. Its projected token expires after 600 seconds and names the OAuth
issuer as its audience. The job reads the application's database username and password.
It receives no Keycloak admin password or web client secret.

The chart passes `targets` only to the job as `VICTUAL_WORKLOAD_TARGETS`. Leave
`workloadDisabler.enabled` at its default of `false` to omit the job and service account.
Disabling the job does not reactivate clients.
