<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>@yield('documentTitle')</title>
    {{-- Brand fonts: Barlow Condensed for headings, Open Sans for body. Clients without web fonts fall back to Arial. --}}
    <link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@600;700&family=Open+Sans:wght@400;600;700&display=swap" rel="stylesheet">
</head>
<body style="font-family: 'Open Sans', Arial, sans-serif; background-color: #dff2f0; margin: 0; padding: 0;">
@php
    $mailSiteName = $siteName ?? config('app.name', 'Haneri');
    $mailFrontendUrl = $frontendUrl ?? env('APP_FRONTEND_URL', 'https://haneri.com');
@endphp
<table width="100%" cellpadding="0" cellspacing="0" style="background-color:#dff2f0; padding:40px 0;">
    <tr>
        <td align="center">
            <table width="600" cellpadding="0" cellspacing="0" style="background-color:#ffffff; border-radius:10px; overflow:hidden;">
                <tr>
                    <td style="background-color:#005D5A; color:#ffffff; text-align:center; padding:20px 0;">
                        <h1 style="margin:0; font-family:'Barlow Condensed', Arial, sans-serif; font-weight:700; font-size:26px; letter-spacing:0.3px;">@yield('title')</h1>
                        @hasSection('subtitle')
                            <div style="margin-top:6px; font-size:14px;">@yield('subtitle')</div>
                        @endif
                    </td>
                </tr>
                <tr>
                    <td style="padding:30px; color:#333333;">
                        @yield('content')

                        <p style="margin-top:30px;">Best Regards,<br>
                            <strong>Team {{ $mailSiteName }}</strong><br>
                            <a href="{{ $mailFrontendUrl }}" style="color:#005D5A;"><b>HANERI ELECTRICALS LLP</b></a>
                        </p>
                    </td>
                </tr>
                <tr>
                    <td style="background-color:#005D5A; color:#ffffff; text-align:center; padding:15px; font-size:12px;">
                        &copy; {{ date('Y') }} {{ $mailSiteName }}. All rights reserved.
                    </td>
                </tr>
            </table>
        </td>
    </tr>
</table>
</body>
</html>
