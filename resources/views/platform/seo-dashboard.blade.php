@extends('layouts.platform')
@section('title', 'SEO Google Watik')

@section('content')
@php
    $maxImpressions = max(1, (float) $chart->max('impressions'));
    $maxClicks = max(1, (float) $chart->max('clicks'));
    $count = max(2, $chart->count());
    $impressionPoints = $chart->values()->map(fn ($row, $i) => round($i / ($count - 1) * 1000, 1).','.round(220 - ($row['impressions'] / $maxImpressions * 185), 1))->join(' ');
    $clickPoints = $chart->values()->map(fn ($row, $i) => round($i / ($count - 1) * 1000, 1).','.round(220 - ($row['clicks'] / $maxClicks * 185), 1))->join(' ');
    $indexed = $articles->filter(fn ($row) => $row['inspection']?->verdict === 'PASS')->count();
    $opportunities = $articles->filter(fn ($row) => filled($row['opportunity']));
@endphp

<div class="flex flex-col justify-between gap-4 lg:flex-row lg:items-end">
    <div>
        <div class="flex items-center gap-3"><img src="{{ asset('images/ai-team/watik.webp') }}" alt="Watik" class="h-12 w-12 rounded-xl object-cover"><div><p class="text-sm font-extrabold uppercase tracking-[.14em] text-emerald-700">Watik · Google Search Console</p><h1 class="mt-1 text-3xl font-black tracking-tight text-[#0B1B3F]">Dashboard SEO Google</h1></div></div>
        <p class="mt-3 max-w-3xl text-sm leading-6 text-slate-500">Pantau penemuan Google, keyword, halaman, posisi, dan kesehatan indeks yokapos.com dari data resmi Search Console.</p>
    </div>
    <div class="flex flex-wrap gap-2">
        <div class="inline-flex rounded-xl border border-slate-200 bg-white p-1 shadow-sm" aria-label="Rentang laporan">
            @foreach([7,28,90] as $days)<a href="{{ route('platform.seo.index',['range'=>$days]) }}" class="rounded-lg px-4 py-2 text-sm font-bold {{ $range === $days ? 'bg-[#0B1B3F] text-white' : 'text-slate-600 hover:bg-slate-50' }}">{{ $days }} hari</a>@endforeach
        </div>
        <form method="POST" action="{{ route('platform.seo.sync') }}">@csrf<button class="h-full rounded-xl bg-emerald-600 px-5 py-2.5 text-sm font-black text-white shadow-sm hover:bg-emerald-700">Sinkronkan sekarang</button></form>
    </div>
</div>

<section class="mt-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
    @foreach([
        ['Klik', number_format($summary['clicks'],0,',','.'), $summary['clicks_change'], 'bg-sky-500'],
        ['Impresi', number_format($summary['impressions'],0,',','.'), $summary['impressions_change'], 'bg-emerald-500'],
        ['CTR', number_format($summary['ctr'],2,',','.').'%', null, 'bg-violet-500'],
        ['Posisi rata-rata', $summary['position'] === null ? '—' : number_format($summary['position'],1,',','.'), null, 'bg-amber-500'],
    ] as [$label,$value,$change,$tone])
    <article class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm"><div class="h-1 w-10 rounded-full {{ $tone }}"></div><p class="mt-5 text-sm font-bold text-slate-500">{{ $label }}</p><div class="mt-2 flex items-end justify-between gap-3"><p class="text-3xl font-black text-[#0B1B3F]">{{ $value }}</p>@if($change !== null)<span class="rounded-lg px-2 py-1 text-xs font-black {{ $change >= 0 ? 'bg-emerald-50 text-emerald-700' : 'bg-rose-50 text-rose-700' }}">{{ $change >= 0 ? '+' : '' }}{{ number_format($change,1,',','.') }}%</span>@endif</div><p class="mt-2 text-xs text-slate-400">Periode {{ $range }} hari terakhir</p></article>
    @endforeach
</section>

<section class="mt-5 rounded-xl border border-slate-200 bg-white p-5 shadow-sm sm:p-6">
    <div class="flex flex-col justify-between gap-3 sm:flex-row sm:items-center"><div><h2 class="text-lg font-black text-[#0B1B3F]">Performa pencarian</h2><p class="mt-1 text-sm text-slate-500">Data final Google; biasanya terlambat sekitar dua hari.</p></div><div class="flex gap-4 text-xs font-bold"><span class="flex items-center gap-2 text-slate-600"><i class="h-2.5 w-2.5 rounded-full bg-emerald-500"></i>Impresi</span><span class="flex items-center gap-2 text-slate-600"><i class="h-2.5 w-2.5 rounded-full bg-sky-500"></i>Klik</span></div></div>
    <div class="mt-6 overflow-x-auto"><svg viewBox="0 0 1000 245" class="h-64 min-w-[720px] w-full" role="img" aria-label="Grafik klik dan impresi {{ $range }} hari"><line x1="0" y1="220" x2="1000" y2="220" stroke="#E2E8F0"/><line x1="0" y1="127" x2="1000" y2="127" stroke="#F1F5F9"/><line x1="0" y1="35" x2="1000" y2="35" stroke="#F1F5F9"/><polyline points="{{ $impressionPoints }}" fill="none" stroke="#10B981" stroke-width="5" stroke-linejoin="round" stroke-linecap="round"/><polyline points="{{ $clickPoints }}" fill="none" stroke="#0EA5E9" stroke-width="4" stroke-linejoin="round" stroke-linecap="round"/></svg></div>
    <div class="flex justify-between text-xs font-semibold text-slate-400"><span>{{ $chart->first()['date']->translatedFormat('d M') }}</span><span>{{ $chart->get((int) floor(($chart->count()-1)/2))['date']->translatedFormat('d M') }}</span><span>{{ $chart->last()['date']->translatedFormat('d M') }}</span></div>
</section>

<div class="mt-5 grid gap-5 xl:grid-cols-2">
    <section class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm"><div class="border-b border-slate-200 px-5 py-4"><h2 class="font-black text-[#0B1B3F]">Keyword teratas</h2><p class="mt-1 text-sm text-slate-500">Query yang memunculkan yokapos.com di Google.</p></div><div class="overflow-x-auto"><table class="w-full min-w-[560px] text-sm"><thead class="bg-slate-50 text-left text-xs uppercase tracking-wider text-slate-500"><tr><th class="px-5 py-3">Keyword</th><th class="px-3 py-3 text-right">Impresi</th><th class="px-3 py-3 text-right">Klik</th><th class="px-3 py-3 text-right">CTR</th><th class="px-5 py-3 text-right">Posisi</th></tr></thead><tbody class="divide-y divide-slate-100">@forelse($topQueries as $row)<tr><td class="max-w-xs px-5 py-3 font-bold text-slate-700">{{ $row['query'] }}</td><td class="px-3 py-3 text-right">{{ number_format($row['impressions'],0,',','.') }}</td><td class="px-3 py-3 text-right">{{ number_format($row['clicks'],0,',','.') }}</td><td class="px-3 py-3 text-right">{{ number_format($row['ctr'],1,',','.') }}%</td><td class="px-5 py-3 text-right font-bold">{{ $row['position'] ?? '—' }}</td></tr>@empty<tr><td colspan="5" class="px-5 py-10 text-center text-slate-400">Google belum mengembalikan data keyword.</td></tr>@endforelse</tbody></table></div></section>
    <section class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm"><div class="border-b border-slate-200 px-5 py-4"><h2 class="font-black text-[#0B1B3F]">Halaman teratas</h2><p class="mt-1 text-sm text-slate-500">Halaman yang paling sering tampil di pencarian.</p></div><div class="divide-y divide-slate-100">@forelse($topPages as $row)<a href="{{ $row['page'] }}" target="_blank" rel="noopener" class="flex items-center justify-between gap-4 px-5 py-4 hover:bg-slate-50"><div class="min-w-0"><p class="truncate text-sm font-bold text-slate-700">{{ parse_url($row['page'],PHP_URL_PATH) ?: '/' }}</p><p class="mt-1 text-xs text-slate-400">Posisi {{ $row['position'] ?? '—' }} · CTR {{ number_format($row['ctr'],1,',','.') }}%</p></div><div class="shrink-0 text-right"><p class="font-black text-[#0B1B3F]">{{ number_format($row['impressions'],0,',','.') }}</p><p class="text-xs text-slate-400">impresi</p></div></a>@empty<div class="px-5 py-10 text-center text-sm text-slate-400">Belum ada data halaman.</div>@endforelse</div></section>
</div>

<section class="mt-5 overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
    <div class="flex flex-col justify-between gap-2 border-b border-slate-200 px-5 py-4 sm:flex-row sm:items-center"><div><h2 class="font-black text-[#0B1B3F]">Status artikel Watik</h2><p class="mt-1 text-sm text-slate-500">Indeks, crawl, canonical, dan peluang optimasi per artikel.</p></div><span class="rounded-lg bg-emerald-50 px-3 py-1.5 text-sm font-black text-emerald-700">{{ $indexed }} / {{ $articles->count() }} terindeks</span></div>
    <div class="overflow-x-auto"><table class="w-full min-w-[900px] text-sm"><thead class="bg-slate-50 text-left text-xs uppercase tracking-wider text-slate-500"><tr><th class="px-5 py-3">Artikel</th><th class="px-4 py-3">Indeks</th><th class="px-4 py-3">Crawl terakhir</th><th class="px-4 py-3 text-right">Impresi</th><th class="px-4 py-3 text-right">Posisi</th><th class="px-5 py-3">Tindakan Watik</th></tr></thead><tbody class="divide-y divide-slate-100">@forelse($articles as $row)<tr><td class="px-5 py-4"><a href="{{ route('articles.show',$row['article']->slug) }}" target="_blank" class="font-bold text-[#0B1B3F] hover:text-emerald-700">{{ $row['article']->title }}</a><p class="mt-1 text-xs text-slate-400">{{ $row['article']->keyword }}</p></td><td class="px-4 py-4"><span class="rounded-lg px-2.5 py-1 text-xs font-black {{ $row['inspection']?->verdict === 'PASS' ? 'bg-emerald-50 text-emerald-700' : 'bg-amber-50 text-amber-700' }}">{{ $row['inspection']?->verdict === 'PASS' ? 'Terindeks' : ($row['inspection']?->coverage_state ?: 'Belum diperiksa') }}</span></td><td class="px-4 py-4 text-slate-500">{{ $row['inspection']?->last_crawl_at?->translatedFormat('d M Y, H:i') ?? '—' }}</td><td class="px-4 py-4 text-right font-bold">{{ number_format($row['totals']['impressions'],0,',','.') }}</td><td class="px-4 py-4 text-right font-bold">{{ $row['totals']['position'] ?? '—' }}</td><td class="max-w-xs px-5 py-4 text-sm {{ $row['opportunity'] ? 'font-semibold text-amber-700' : 'text-slate-400' }}">{{ $row['opportunity'] ?? 'Tidak ada masalah terdeteksi' }}</td></tr>@empty<tr><td colspan="6" class="px-5 py-10 text-center text-slate-400">Watik belum memiliki artikel terbit.</td></tr>@endforelse</tbody></table></div>
</section>

<div class="mt-5 grid gap-5 lg:grid-cols-3">
    <section class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm lg:col-span-2"><h2 class="font-black text-[#0B1B3F]">Peluang optimasi</h2><div class="mt-4 grid gap-3 sm:grid-cols-2">@forelse($opportunities as $row)<article class="rounded-xl border border-amber-200 bg-amber-50 p-4"><p class="text-sm font-black text-amber-950">{{ $row['article']->title }}</p><p class="mt-2 text-sm leading-6 text-amber-800">{{ $row['opportunity'] }}</p></article>@empty<p class="text-sm text-slate-400">Belum ada peluang yang memenuhi ambang data Watik.</p>@endforelse</div></section>
    <section class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm"><h2 class="font-black text-[#0B1B3F]">Koneksi Google</h2><dl class="mt-4 space-y-3 text-sm"><div class="flex justify-between gap-3"><dt class="text-slate-500">Status</dt><dd class="font-black {{ $google->ready() ? 'text-emerald-700' : 'text-rose-700' }}">{{ $google->ready() ? 'Terhubung' : 'Belum terhubung' }}</dd></div><div class="flex justify-between gap-3"><dt class="text-slate-500">Properti</dt><dd class="font-bold text-slate-700">{{ $google->site() }}</dd></div><div class="flex justify-between gap-3"><dt class="text-slate-500">Pemeriksaan terakhir</dt><dd class="text-right font-bold text-slate-700">{{ $latestInspection?->inspected_at?->translatedFormat('d M, H:i') ?? '—' }}</dd></div><div class="flex justify-between gap-3"><dt class="text-slate-500">Referring URL</dt><dd class="font-bold text-slate-700">{{ $referringUrls->count() }}</dd></div></dl><a href="https://search.google.com/search-console?resource_id=sc-domain:yokapos.com" target="_blank" rel="noopener" class="mt-5 block rounded-xl border border-slate-300 px-4 py-3 text-center text-sm font-black text-slate-700 hover:bg-slate-50">Buka Search Console</a></section>
</div>
@endsection
