# Transactional email setup

The backend sends State Administrator invitations synchronously through Laravel Notifications. Configure the Laravel backend host (not the Vercel frontend) with an external mail provider before sending production invitations.

## Resend SMTP

Resend is configured through Laravel's existing SMTP mailer. Resend's SMTP host is `smtp.resend.com`; use username `resend` and your Resend API key as the password. Port `587` uses TLS. See [Resend SMTP settings](https://resend.com/changelog/smtp-service).

1. Add a sending domain in Resend.
2. Publish the exact SPF/DKIM DNS records Resend displays for that domain, then wait for the domain to verify.
3. Create a sending API key. Keep it private; do not commit it or paste it into chat.
4. Add these environment variables to the Laravel backend hosting environment:

```dotenv
MAIL_MAILER=smtp
MAIL_HOST=smtp.resend.com
MAIL_PORT=587
MAIL_USERNAME=resend
MAIL_PASSWORD=<Resend API key>
MAIL_ENCRYPTION=tls
MAIL_TIMEOUT=15
MAIL_FROM_ADDRESS=no-reply@<verified-domain>
MAIL_FROM_NAME="ElectionWatch"
FRONTEND_URL=https://<your-frontend-domain>
```

`MAIL_FROM_ADDRESS` must use a sender domain verified in Resend. Configure `FRONTEND_URL` to the deployed PWA so invitation links open the correct site.

5. Redeploy or clear Laravel's cached config on the backend host:

```sh
php artisan config:clear
php artisan config:cache
```

6. Retry a pending invitation from Elections & Schedules. The invitation screen records provider errors as failed delivery and exposes a retry action.

The local `.env` is intentionally not changed because no provider credentials or verified sender domain are available in the workspace. It currently uses Laravel's `log` mailer, which writes messages to backend logs rather than sending them. Invitation delivery now reports this as failed instead of claiming the email was sent.
