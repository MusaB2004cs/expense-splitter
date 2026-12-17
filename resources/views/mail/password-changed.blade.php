@extends('mail.layout')

@section('title', 'تغيّرت كلمة مرورك – قطّة')

@section('content')
    <p style="margin:0 0 12px;">هلا {{ $userName }}،</p>
    <p style="margin:0 0 12px;">كلمة مرور حسابك في قطّة تغيّرت، وسجّلنا خروجك من كل الأجهزة.</p>
    <p style="margin:0; font-size:14px; color:#4f5f5b;">إذا مو أنت اللي غيّرتها، غيّرها على طول من «نسيت كلمة المرور؟» في صفحة تسجيل الدخول.</p>
@endsection
