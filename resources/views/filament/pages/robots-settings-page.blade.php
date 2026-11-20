@php
    $report = $this->sitemapReport();
    $contents = $report['contents'];
    $entries = $contents->entries;
    $latest = $contents->latestModification();
@endphp

<x-filament-panels::page>

    <a href="{{ \App\Filament\Pages\WebsiteContentPage::getUrl() }}"
        class="inline-flex items-center gap-1 text-sm font-medium text-primary-600 hover:text-primary-500 dark:text-primary-400">
        &larr; {{ __('admin.cms.website_content_sections_back') }}
    </a>

    {{--
        The sitemap panel is read-only on purpose: the file is generated from
        each page's SEO settings, so the way to change it is to change those,
        not to edit XML here. Everything below is the very object the public
        endpoint renders, so it can never disagree with what is served.
    --}}
    <div class="fi-section rounded-xl bg-white shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
        <div class="fi-section-content px-6 py-6 space-y-5">

            <div>
                <h3 class="text-base font-semibold text-gray-950 dark:text-white">
                    {{ __('admin.cms.sitemap_panel_title') }}
                </h3>
                <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                    {{ __('admin.cms.sitemap_panel_description') }}
                    {{ $report['localized_urls'] ? 'Locale-prefixed URLs with shared paths and journey slugs.' : '' }}
                    {{ $contents->generatedAt->toDayDateTimeString() }}
                </p>
            </div>

            <dl class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
                <div>
                    <dt class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('admin.cms.sitemap_stat_url') }}</dt>
                    <dd class="mt-1 text-sm break-all">
                        <a href="{{ $report['url'] }}" target="_blank" rel="noopener noreferrer"
                            class="text-primary-600 hover:text-primary-500 dark:text-primary-400">{{ $report['url'] }}</a>
                    </dd>
                </div>
                <div>
                    <dt class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('admin.cms.sitemap_stat_total') }}</dt>
                    <dd class="mt-1 text-sm font-semibold text-gray-950 dark:text-white">{{ number_format($contents->count()) }}</dd>
                </div>
                <div>
                    <dt class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('admin.cms.sitemap_stat_included') }}</dt>
                    <dd class="mt-1 text-sm text-gray-950 dark:text-white">
                        {{ __('admin.cms.sitemap_stat_pages', ['count' => number_format($report['counts']['page'] ?? 0)]) }}
                        &middot;
                        {{ __('admin.cms.sitemap_stat_journeys', ['count' => number_format($report['counts']['journey'] ?? 0)]) }}
                    </dd>
                </div>
                <div>
                    <dt class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('admin.cms.sitemap_stat_generation') }}</dt>
                    <dd class="mt-1 text-sm text-gray-950 dark:text-white">
                        {{ $report['is_cached']
                            ? __('admin.cms.sitemap_state_cached', ['minutes' => $report['cache_ttl_minutes']])
                            : __('admin.cms.sitemap_state_fresh') }}
                    </dd>
                </div>
            </dl>

            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <div>
                    <dt class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('admin.cms.sitemap_stat_languages') }}</dt>
                    {{--
                        A per-language breakdown only means something where a
                        page has a different URL per language. This site
                        serves one URL per page in every language, so it says
                        that instead — a breakdown would read as a warning
                        that five languages are missing when nothing is.
                    --}}
                    <dd class="mt-1 flex flex-wrap gap-1.5">
                        @if (! $report['localized_urls'])
                            <span class="text-sm text-gray-500 dark:text-gray-400">
                                {{ __('admin.cms.sitemap_languages_single_url', ['count' => $report['language_count']]) }}
                            </span>
                        @else
                            @forelse ($report['locales'] as $locale => $count)
                                <span class="inline-flex items-center gap-1 rounded-md bg-gray-100 px-2 py-0.5 text-xs font-medium text-gray-700 dark:bg-white/10 dark:text-gray-200">
                                    {{ \App\Support\Localization\PublicLocales::nativeName($locale) }}
                                    <span class="text-gray-400 dark:text-gray-500">{{ $count }}</span>
                                </span>
                            @empty
                                <span class="text-sm text-gray-500 dark:text-gray-400">{{ __('admin.cms.sitemap_languages_none') }}</span>
                            @endforelse
                        @endif
                    </dd>
                </div>
                <div>
                    <dt class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('admin.cms.sitemap_stat_last_modified') }}</dt>
                    <dd class="mt-1 text-sm text-gray-950 dark:text-white">
                        {{ $latest?->toDayDateTimeString() ?? __('admin.cms.sitemap_last_modified_none') }}
                    </dd>
                </div>
            </div>

            {{--
                A record flagged for the sitemap that could not supply a URL.
                Shown rather than silently skipped: otherwise a page an admin
                published and ticked would simply never appear, with nothing
                anywhere saying why.
            --}}
            @if ($contents->errors !== [])
                <div class="rounded-lg bg-danger-50 p-4 ring-1 ring-danger-600/20 dark:bg-danger-400/10 dark:ring-danger-400/30">
                    <p class="text-sm font-medium text-danger-700 dark:text-danger-400">{{ __('admin.cms.sitemap_errors_title') }}</p>
                    <ul class="mt-2 list-disc space-y-1 ps-5 text-sm text-danger-700 dark:text-danger-400">
                        @foreach ($contents->errors as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            @if ($contents->warnings !== [])
                <div role="status">
                    <p>Missing translations or indexability restrictions</p>
                    <ul>
                        @foreach ($contents->warnings as $warning)
                            <li>{{ $warning }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            <details class="group">
                <summary class="cursor-pointer text-sm font-medium text-primary-600 hover:text-primary-500 dark:text-primary-400">
                    {{ __('admin.cms.sitemap_preview_toggle', ['count' => number_format($contents->count())]) }}
                </summary>
                <div class="mt-3 max-h-96 overflow-y-auto rounded-lg ring-1 ring-gray-950/5 dark:ring-white/10">
                    <table class="w-full text-start text-sm">
                        <thead class="bg-gray-50 dark:bg-white/5">
                            <tr>
                                <th class="px-3 py-2 text-start font-medium text-gray-500 dark:text-gray-400">{{ __('admin.cms.sitemap_preview_url') }}</th>
                                <th class="px-3 py-2 text-start font-medium text-gray-500 dark:text-gray-400">{{ __('admin.cms.sitemap_preview_source') }}</th>
                                <th class="px-3 py-2 text-start font-medium text-gray-500 dark:text-gray-400">{{ __('admin.cms.sitemap_preview_language') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-950/5 dark:divide-white/10">
                            @foreach ($entries as $entry)
                                <tr>
                                    <td class="px-3 py-2 break-all text-gray-950 dark:text-white">{{ $entry->url }}</td>
                                    <td class="px-3 py-2 text-gray-500 dark:text-gray-400">
                                        {{ $entry->source === \App\Support\Seo\SitemapEntry::SOURCE_PAGE
                                            ? __('admin.cms.sitemap_source_page')
                                            : __('admin.cms.sitemap_source_journey') }}
                                        <span class="text-gray-400 dark:text-gray-500">({{ $entry->label }})</span>
                                    </td>
                                    <td class="px-3 py-2 text-gray-500 dark:text-gray-400">
                                        {{ $entry->locale ? \App\Support\Localization\PublicLocales::nativeName($entry->locale) : '—' }}
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </details>

        </div>
    </div>

    <div class="fi-section rounded-xl bg-white shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
        <div class="fi-section-content px-6 py-6">
            {{ $this->form }}
        </div>
    </div>

</x-filament-panels::page>
