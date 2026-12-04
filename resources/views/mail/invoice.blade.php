{{-- Factuurmail aan Bol-klanten. Bol verbiedt links naar de eigen winkel: alleen links naar het artikel op bol, geen footer, geen adres. --}}
<!DOCTYPE html>
<html lang="{{ $locale }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="x-apple-disable-message-reformatting">
    <meta name="format-detection" content="telephone=no, date=no, address=no, email=no">
    <title>{{ $texts['subject'] }}</title>
</head>
<body style="margin:0; padding:0; background-color:#f5f5f4; font-family:Helvetica, Arial, sans-serif; color:#292524;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:#f5f5f4;">
        <tr>
            <td align="center" style="padding:24px 12px;">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:560px; background-color:#ffffff; border-top:6px solid {{ $color }};">
                    <tr>
                        <td style="padding:28px 28px 8px 28px;">
                            @if ($logoUrl)
                                <img src="{{ $logoUrl }}" alt="{{ $siteName }}" width="140" style="display:block; max-width:140px; height:auto; border:0;">
                            @else
                                <p style="margin:0; font-size:20px; font-weight:bold; color:{{ $color }};">{{ $siteName }}</p>
                            @endif
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:12px 28px; font-size:15px; line-height:1.6;">
                            <p style="margin:0 0 16px 0;">{!! nl2br(e($texts['body'])) !!}</p>

                            @if (! empty($texts['review_text']))
                                <p style="margin:0 0 16px 0; padding:14px 16px; border-left:4px solid {{ $color }}; background-color:#fafaf9;">{!! nl2br(e($texts['review_text'])) !!}
                                    @foreach ($links as $link)
                                        <br><br><a href="{{ $link['url'] }}" style="color:{{ $color }}; font-weight:bold;">{{ count($links) === 1 ? $texts['link_label'] : str_replace(':item:', $link['title'], $texts['link_label_named']) }}</a>
                                    @endforeach
                                </p>
                            @endif

                            <p style="margin:0 0 16px 0;">{{ $texts['closing'] }}<br>{{ $siteName }}</p>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
