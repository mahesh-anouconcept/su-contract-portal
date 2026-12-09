<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <meta name="referrer" content="no-referrer">
    <title>@yield('title') · Southern Uniforms</title>
    <style>
        body { margin: 0; font-family: system-ui, sans-serif; background: #EFF1F5; color: #010F1C; }
        main { max-width: 28rem; margin: 4rem auto; padding: 2rem; background: #fff; border-radius: .75rem; }
        img { height: 3rem; }
        h1 { font-size: 1.4rem; color: #242256; }
        label { display: block; margin-top: 1rem; font-weight: 600; }
        input { width: 100%; box-sizing: border-box; padding: .6rem; margin-top: .3rem; border: 1px solid #bbb; border-radius: .4rem; }
        button { margin-top: 1.5rem; width: 100%; padding: .7rem; border: 0; border-radius: .4rem; background: #242256; color: #fff; font-weight: 600; cursor: pointer; }
        .error { color: #b00020; margin-top: .3rem; }
    </style>
</head>
<body>
<main>
    <img src="{{ asset('images/brand/logo.png') }}" alt="Southern Uniforms">
    @yield('content')
</main>
</body>
</html>
