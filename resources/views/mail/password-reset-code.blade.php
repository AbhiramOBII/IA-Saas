<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reset your password</title>
</head>
<body style="margin:0;padding:0;background:#F8FAFC;font-family:'Helvetica Neue',Helvetica,Arial,sans-serif;">

    <table width="100%" cellpadding="0" cellspacing="0" style="background:#F8FAFC;padding:40px 0;">
        <tr>
            <td align="center">
                <table width="560" cellpadding="0" cellspacing="0"
                       style="background:#ffffff;border-radius:16px;overflow:hidden;box-shadow:0 4px 24px rgba(0,0,0,.07);">

                    {{-- Header --}}
                    <tr>
                        <td style="background:#3F51B5;padding:32px 40px;">
                            <table cellpadding="0" cellspacing="0">
                                <tr>
                                    <td style="width:36px;height:36px;background:#5C6BC0;border-radius:10px;text-align:center;vertical-align:middle;">
                                        <span style="color:#ffffff;font-size:18px;font-weight:bold;">&#9889;</span>
                                    </td>
                                    <td style="padding-left:12px;">
                                        <span style="color:#ffffff;font-size:15px;font-weight:600;letter-spacing:.3px;">Intelligent Accelerators</span>
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>

                    {{-- Body --}}
                    <tr>
                        <td style="padding:40px;">
                            <p style="margin:0 0 8px;font-size:22px;font-weight:700;color:#0F172A;">
                                Reset your password
                            </p>
                            <p style="margin:0 0 28px;font-size:15px;color:#64748B;line-height:1.6;">
                                Hi {{ $userName }}, enter the code below in the Intelligent Accelerators app to choose a new password.
                                It expires in <strong>{{ $expiresInMinutes }} minutes</strong>.
                            </p>

                            <div style="background:#F1F5F9;border-radius:12px;padding:28px;text-align:center;margin-bottom:28px;">
                                <p style="margin:0 0 6px;font-size:12px;font-weight:600;color:#94A3B8;text-transform:uppercase;letter-spacing:1px;">
                                    Reset Code
                                </p>
                                <p style="margin:0;font-size:42px;font-weight:700;color:#3F51B5;letter-spacing:10px;">
                                    {{ $code }}
                                </p>
                            </div>

                            <p style="margin:0;font-size:13px;color:#94A3B8;line-height:1.6;">
                                If you didn't ask to reset your password, you can ignore this email. Your password stays the same, and nobody can use this code without access to your inbox.
                            </p>
                        </td>
                    </tr>

                    {{-- Footer --}}
                    <tr>
                        <td style="padding:20px 40px 32px;border-top:1px solid #F1F5F9;">
                            <p style="margin:0;font-size:12px;color:#CBD5E1;text-align:center;">
                                &copy; {{ date('Y') }} Intelligent Accelerators. All rights reserved.
                            </p>
                        </td>
                    </tr>

                </table>
            </td>
        </tr>
    </table>

</body>
</html>
