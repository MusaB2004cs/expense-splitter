<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="x-apple-disable-message-reformatting">
    <title>@yield('title')</title>
</head>
<body style="margin:0; padding:0; background-color:#eef3f2; -webkit-text-size-adjust:100%;">
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="background-color:#eef3f2;">
        <tr>
            <td align="center" style="padding:24px 12px;">
                <table role="presentation" dir="rtl" width="100%" cellspacing="0" cellpadding="0" border="0" style="max-width:480px; background-color:#ffffff; border:1px solid #dbe6e3; border-radius:16px;">
                    <tr>
                        <td style="background-color:#08806F; border-radius:16px 16px 0 0; padding:18px 24px; text-align:right; font-family:Tahoma, 'Segoe UI', Arial, sans-serif; font-size:22px; line-height:1.4; font-weight:bold; color:#ffffff;">
                            قطّة
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:28px 24px 12px; text-align:right; font-family:Tahoma, 'Segoe UI', Arial, sans-serif; font-size:16px; line-height:1.8; color:#1c2b28;">
                            @yield('content')
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:16px 24px 22px; border-top:1px solid #eef3f2; text-align:right; font-family:Tahoma, 'Segoe UI', Arial, sans-serif; font-size:12px; line-height:1.7; color:#5f6f6b;">
                            هذي رسالة تلقائية من قطّة، ما يحتاج ترد عليها.
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
