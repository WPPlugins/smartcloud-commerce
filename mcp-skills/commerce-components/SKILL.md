---
name: commerce-components
description: Inspect and prepare Commerce components
---
# Inspect and prepare Commerce components

Inspect the tools advertised by the connected site before invoking an ability. Use the exposed name and input schema for that connection; availability and permissions vary.

1. Call `smartcloud-commerce/get-runtime-capabilities` and `smartcloud-commerce/list-components` to inspect readiness and available components.
2. Call `smartcloud-commerce/get-component-schema` with the selected `component`. Build `spec` from the returned semantic schema and current site configuration.
3. Call `smartcloud-commerce/materialize-component` with `component` and `spec`, then `smartcloud-commerce/validate-block-tree` with the returned candidate blocks when validation is needed. Materialization creates canonical blocks without saving a post. Use the site's existing governed draft workflow to place them; do not claim they were saved or published.

Respect missing requirements and validation errors. Do not invent component attributes or bypass site restrictions.

Components include Stripe pricing table and buy button, checkout and customer portal buttons, current entitlements, protected content, sales presentation, subscription management and article link. Use current schema and configured IDs or URLs; do not invent destinations. Materialization does not execute checkout or prove backend authorization. Commerce Pro actions require an independently configured and authorized backend.

With the Commerce read grant, call `smartcloud-commerce/get-entitlement-configuration` for the active site's saved mapping, mode and configuration revision. Compare the selected feature with its intended Cognito groups and check reported WordPress feature/group mismatches. An independent test should verify Stripe entitlement reconciliation, updated identity claims and access to the intended resources. Test customer access in a sandbox with separate approved identities.

Use `smartcloud-commerce/list-stripe-catalog` to read existing products, prices or Feature lookup keys. Pass `nextCursor` back as `cursor` to read another page of the same resource. Use the saved connection mode and the catalog results from the same site when planning a subscription family or mapping proposal.

Read `smartcloud-commerce/get-subscription-families` with `stage: "published"` for active definitions or `stage: "draft"` for proposed settings. Compare family membership, price IDs, and allowed transitions with the intended plans. Give the site owner the proposed changes and the observed revision for review.

When a reader returns `status: "not_configured"`, use the `reasonCode` to identify the prerequisite.

- `SITE_CONNECTION_REQUIRED` means the active WordPress backend profile needs its WP Suite site connection.
- `COMMERCE_SETTINGS_MISSING` means the connected site has no saved Commerce configuration. Check the Cloud Deployment association and Commerce settings.
- `BACKEND_NOT_LINKED` means the saved settings have no Commerce runtime endpoint. Check the existing Cloud Deployment before provisioning anything.
- `STRIPE_NOT_CONNECTED` means the site's Stripe catalog needs a Stripe connection. Connect the intended Stripe account under Commerce → Stripe connection.

Use the family revision and returned records as saved. An empty list at revision zero is valid. A Commerce runtime link and a Stripe site connection are independent. Treat a failed or denied read as an unavailable observation.
