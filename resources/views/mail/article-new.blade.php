{{-- Lane long-posts (W-0749): plain-text mail. Plain text is never read as markup, so the words are printed as they are. --}}
{!! $writer !!} published a new article.

{!! $articleTitle !!}
@if ($summary !== '')

{!! $summary !!}
@endif

Read it here:
{!! $articleUrl !!}

You get this mail because you asked for new articles from {!! $writer !!}.
To stop these mails, open this link:
{!! $unsubscribeUrl !!}
