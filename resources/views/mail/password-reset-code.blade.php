@extends('mail.layout')

@section('title', 'رمز استعادة كلمة المرور – قطّة')

@section('content')
    <p style="margin:0 0 12px;">هلا {{ $userName }}،</p>
    <p style="margin:0 0 20px;">هذا رمزك لاستعادة كلمة المرور في قطّة:</p>

    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0">
        <tr>
            <td align="center" style="padding:0 0 20px;">
                {{-- letter-spacing يضيف مسافة بعد آخر رقم أيضاً، فالحشوة اليمنى أقل بنفس المقدار ليبقى الرمز في المنتصف --}}
                <div dir="ltr" style="display:inline-block; padding:14px 14px 14px 24px; background-color:#e7f4f1; border:1px solid #b5ddd5; border-radius:12px; font-family:'Courier New', Courier, monospace; font-size:34px; line-height:1.2; font-weight:bold; letter-spacing:10px; color:#08806F;">{{ $code }}</div>
            </td>
        </tr>
    </table>

    <p style="margin:0 0 12px;">الرمز صالح {{ $minutes }} دقائق بس.</p>
    <p style="margin:0; font-size:14px; color:#4f5f5b;">إذا ما طلبت هذا الرمز، تجاهل الرسالة وكلمة مرورك بتظل زي ما هي.</p>
@endsection
