{{-- Lane long-posts (W-0749): plain-text mail. Plain text is never read as markup, so the words are printed as they are. --}}
{!! __('Someone asked to get new articles from :writer at this address.', ['writer' => $writer]) !!}

{!! __('To confirm, open this link and press the button:') !!}
{!! $confirmUrl !!}

{!! __('If you did not ask for this, do nothing. No mail is sent to this address until it is confirmed.') !!}
