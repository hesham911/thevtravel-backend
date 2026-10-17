<x-mail::message>
# {{ __('api.portfolio.mail.greeting') }}

{{ __('api.portfolio.mail.intro') }}

{{ __('api.portfolio.mail.outro') }}

{{ __('api.portfolio.mail.signature', ['company' => config('app.name')]) }}
</x-mail::message>
