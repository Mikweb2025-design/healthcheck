# Home Assistant

Two ways, both send only the daily summary (readiness, sleep score, radar level, steps, …), never files or raw data.
Both need the administrator switch **Allow a user webhook** (*Administration settings → Health Check*).

## 1. REST sensor (Home Assistant polls)

In Health Check: *Data → Home Assistant & webhook → Create read-only token*. Copy the token once. Put it into
`secrets.yaml` as `healthcheck_token: "Bearer hcr_…"` and add to `configuration.yaml`:

```yaml
rest:
  - resource: https://cloud.example.org/index.php/apps/healthcheck/api/summary/daily
    headers:
      Authorization: !secret healthcheck_token
    scan_interval: 3600
    sensor:
      - name: "Health readiness"
        value_template: "{{ value_json.readiness }}"
        unit_of_measurement: "points"
        json_attributes: [readiness_suggestion, sleep_score, sleep_minutes, sleep_debt_min, bedtime, radar_level, steps, resting_hr, acwr, form, newest_day]
      - name: "Health sleep score"
        value_template: "{{ value_json.sleep_score }}"
      - name: "Health steps"
        value_template: "{{ value_json.steps }}"
        unit_of_measurement: "steps"
      - name: "Health radar"
        value_template: "{{ value_json.radar_level }}"
```

Example automation (soft light when the body radar says "alert"):

```yaml
automation:
  - alias: "Health radar: quiet evening"
    trigger:
      - platform: time
        at: "19:00:00"
    condition:
      - condition: state
        entity_id: sensor.health_radar
        state: "alert"
    action:
      - service: notify.mobile_app_phone
        data:
          message: "Your body radar shows strain today. An easy evening may help (not medical advice)."
```

## 2. Signed webhook (Health Check pushes)

*Data → Settings*: webhook URL, **New secret**, tick **Send the daily summary** and choose the hour. Once a day, from that hour
on (in your time zone) and only when there is fresh data, Health Check POSTs:

```json
{"event":"daily","user":"alice","ts":1796328000,"nonce":"…","payload":"","data":{ …the summary above… }}
```

**Note:** Nextcloud only calls `https` addresses (or `http` on localhost) and refuses private LAN addresses by default. Home Assistant on your LAN needs `occ config:system:set allow_local_remote_servers --value=true --type=boolean`, or publish the webhook through a reverse proxy with HTTPS. The REST sensor (way 1) has no such limit.

with the header `X-HC-Signature: sha256=HMAC_SHA256(secret, "<ts>.<event>.<user>.<nonce>.<payload>")`. A Home Assistant
webhook trigger cannot check HMAC itself, so use a long random webhook id, or let n8n / a small proxy verify the signature
(the same as for the weekly report). Automation for the webhook id `healthcheck-daily-<random>`:

```yaml
automation:
  - alias: "Health Check daily"
    trigger:
      - platform: webhook
        webhook_id: healthcheck-daily-change-me
        allowed_methods: [POST]
        local_only: false
    action:
      - service: input_number.set_value
        target: { entity_id: input_number.health_readiness }
        data: { value: "{{ trigger.json.data.readiness | default(0) }}" }
```

Not medical advice. The readiness and sleep numbers compare you with your own past.

## Early Warning event

With *Warning -> Settings -> Send the event early_warning to my Home Assistant webhook* (and the administrator allowing webhooks) the app sends one extra signed
event per Early Warning episode, in the same format as above: `{"event":"early_warning", ... "data":{"level":"alert","day":"2026-12-10","score":..,"deviating":[..],"streak":..,"sensitivity":"normal","episode_start":"2026-12-08"}}`.
The daily summary also contains `early_warning_level` (`calm`, `watch`, `alert` or `null`).
