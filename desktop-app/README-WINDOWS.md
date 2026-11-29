# RYICHIE BULK MESSENGER — Windows Desktop Installer

This is an **online desktop client**. It does not bundle PHP, MySQL, SMS/WhatsApp providers, or the server database. Your PHP application stays on your HTTPS VPS. The installed Windows app opens that hosted application in a secured Electron window.

## Build the Windows installer

Build on Windows 10/11 (64-bit), with Node.js LTS installed.

1. Extract this project.
2. Open PowerShell in `desktop-app`.
3. Run `npm install` then `npm run dist:win`.
4. The installer is created in `desktop-app\dist\RYICHIE-BULK-MESSENGER-Setup-1.0.0.exe`.

The installer creates Start Menu and Desktop shortcuts.

## First launch

1. Install and open RYICHIE BULK MESSENGER.
2. Enter the HTTPS address of your deployed PHP application, e.g. `https://messenger.yourdomain.com`.
3. Sign in using your existing account.

The server address is stored in the Windows user's Electron application data folder, not in the installer package.

## Build automatically with GitHub Actions

Push this project to a GitHub repository. The workflow `.github/workflows/build-windows-installer.yml` builds the Windows NSIS installer and publishes it as a downloadable workflow artifact. You can also run it manually from the Actions tab.

## Security and deployment requirements

- Deploy the PHP application to a VPS with a valid HTTPS certificate before connecting.
- Keep `.env`, database credentials, provider API keys, SMTP passwords, and storage outside the public web root.
- Do not put server secrets in this desktop project.
- The desktop wrapper blocks navigation to other origins inside the app; ordinary external HTTPS links open in the default browser.
- This installer is x64 and is not code-signed, so Windows SmartScreen may show an unknown-publisher warning until you apply a code-signing certificate.
- An internet connection is required for login, messaging, reports, and synchronisation.

## Important source status

The supplied Phase 7 ZIP README itself describes the application as untested and its phase table as only completed through Phase 6, with WhatsApp Phase 4b pending. The desktop wrapper does not certify or complete those server-side features. Test the PHP/database application and deploy the server before production use.
