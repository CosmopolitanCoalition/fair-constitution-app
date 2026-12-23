{{-- Lane long-posts (W-0749): plain-text mail. Plain text is never read as markup, so the words are printed as they are. --}}
{!! __(':writer published a new article.', ['writer' => $writer]) !!}

{!! $articleTitle !!}
@if ($summary !== '')

{!! $summary !!}
@endif

{!! __('Read it here:') !!}
{!! $articleUrl !!}

{!! __('You get this mail because you asked for new articles from :writer.', ['writer' => $writer]) !!}
{!! __('To stop these mails, open this link:') !!}
{!! $unsubscribeUrl !!}
