# Sugus AI iOS unsigned shell

This branch contains the focused Capacitor iOS shell for the Sugus site only.
It is built on GitHub Actions without a signing identity and produces an unsigned IPA
for enterprise-signing handoff.

- Bundle identifier: `ai.sugus.app`
- Shell version: `1.0.2` (build `3`)
- Site loaded by WebView: `https://sugus.ai/ai/Home.html`
- OAuth callback scheme: `sugusai://oauth/callback`
- Local offline fallback: `App/App/public/index.html`
- Workflow: `.github/workflows/ios-sugus-unsigned.yml`

## Trigger

Push to `ios-sugus-shell` or run the workflow manually. The workflow uploads an
unsigned IPA artifact and force-pushes the IPA to the `ios-sugus-ipa` branch under
`ios-dist/SugusAI-unsigned.ipa`.

The IPA is unsigned on purpose. It needs enterprise signing before distribution.
