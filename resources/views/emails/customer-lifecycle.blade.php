<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $heading }}</title>
    <style>
        @media (max-width: 600px) { .email-card { width: 100% !important; } .email-padding { padding: 25px 20px !important; } }
    </style>
</head>
<body style="margin:0;background:#f5f3ef;color:#282724;font-family:Arial,Helvetica,sans-serif;">
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background:#f5f3ef;padding:28px 12px;">
        <tr><td align="center">
            <table role="presentation" class="email-card" width="560" cellspacing="0" cellpadding="0" style="width:100%;max-width:560px;background:#ffffff;border-radius:18px;overflow:hidden;">
                <tr><td style="height:8px;background:#ef5429;font-size:0;line-height:0;">&nbsp;</td></tr>
                <tr><td class="email-padding" style="padding:36px 40px 12px;">
                    <p style="margin:0 0 24px;color:#ef5429;font-size:13px;font-weight:bold;letter-spacing:2px;">ORION CAFE SPOT</p>
                    <p style="margin:0 0 12px;color:#77736e;font-size:15px;">Hi {{ $firstName }},</p>
                    <h1 style="margin:0 0 16px;color:#282724;font-size:28px;line-height:1.25;">{{ $heading }}</h1>
                    <p style="margin:0 0 14px;color:#514e49;font-size:16px;line-height:1.65;">{{ $bodyText }}</p>
                    <div style="margin:22px 0;padding:17px 19px;border-radius:12px;background:#faf4ef;color:#514e49;font-size:15px;line-height:1.6;">{{ $detail }}</div>
                    <p style="margin:20px 0 30px;color:#77736e;font-size:14px;line-height:1.6;">We look forward to seeing you again.</p>
                </td></tr>
                <tr><td style="padding:18px 40px 24px;border-top:1px solid #eeeae5;color:#8a8680;font-size:12px;line-height:1.5;">This message is about your ORION CAFE SPOT loyalty card.</td></tr>
            </table>
        </td></tr>
    </table>
</body>
</html>
