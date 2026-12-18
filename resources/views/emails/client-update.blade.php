<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    {{-- Laid out as the invoice and proposal emails: the logo, then the
         message (ClientUpdate::messageHtml, already safe to print), then
         the link to stop. --}}
    @php($font = "'Inter Tight', Helvetica, Arial, sans-serif")
    <style>
        @font-face { font-family: 'Inter Tight'; src: url('{{ url('/webfonts/InterTight/InterTight-Variable-Latin.woff2') }}') format('woff2'); font-weight: 100 900; font-style: normal; }
    </style>
</head>
<body style="margin:0; padding:0; background-color:#f4f4f5; font-family: {!! $font !!};">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background-color:#f4f4f5; padding: 24px 0;">
        <tr>
            <td align="center">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:520px; background-color:#ffffff; border-radius:8px; overflow:hidden; font-family: {!! $font !!};">
                    <tr>
                        <td style="padding: 32px 32px 18px; font-family: {!! $font !!};">
                            <img src="{{ $studio->logoPngUrl() }}" alt="{{ $studio->name }}" width="180" style="display:block; margin-bottom: 28px;">
                            {!! $messageHtml !!}
                        </td>
                    </tr>
                    <tr>
                        <td style="padding: 0 32px 28px; font-size:12px; line-height:18px; color:#8a8f94; font-family: {!! $font !!};">
                            @if ($unsubscribeUrl)
                                <a href="{{ $unsubscribeUrl }}" style="color:#8a8f94; text-decoration:underline;">Unsubscribe from further updates.</a>
                            @else
                                <span style="text-decoration:underline;">Unsubscribe from further updates.</span>
                            @endif
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
