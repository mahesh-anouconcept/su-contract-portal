<!DOCTYPE html>
<html lang="en-AU" class="fi min-h-screen">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>You can’t open this page</title>
    @vite(\App\Support\ShellTheme::STAFF_THEME)
</head>
<body class="fi-body min-h-screen bg-[#f6f7f9] font-sans antialiased dark:bg-gray-950">
    <main class="mx-auto flex min-h-screen max-w-xl items-center justify-center px-4 py-10">
        <div class="flex w-full flex-col items-center gap-3 rounded-2xl border border-[#e4e7ec] bg-white p-8 text-center shadow-sm" data-test="forbidden">
            <span class="flex size-12 items-center justify-center rounded-xl bg-[#f2f4f7] text-[#667085]">
                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" class="size-6" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M16.5 10.5V6.75a4.5 4.5 0 1 0-9 0v3.75m-.75 11.25h10.5a2.25 2.25 0 0 0 2.25-2.25v-6.75a2.25 2.25 0 0 0-2.25-2.25H6.75a2.25 2.25 0 0 0-2.25 2.25v6.75a2.25 2.25 0 0 0 2.25 2.25Z" /></svg>
            </span>
            <h1 class="text-lg font-semibold leading-7 text-[#0e1726]">You can’t open this page</h1>
            <p class="text-sm leading-5 text-[#475467]">Your role doesn’t include contracts. Ask a super admin to add it.</p>
            <a href="{{ url('/admin') }}" class="mt-2 inline-flex h-9 items-center rounded-lg bg-[#242256] px-3.5 text-sm font-medium text-white hover:bg-[#302d73]">Go to the dashboard</a>
            <p class="text-xs leading-4 text-[#667085]">Error 403</p>
        </div>
    </main>
</body>
</html>
