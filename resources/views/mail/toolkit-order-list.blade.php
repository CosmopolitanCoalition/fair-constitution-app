{{-- W-1050: plain-text mail. Plain text is never read as markup, so the words are printed as they are. --}}
{!! trans_choice('{1} The file with this mail lists :count toolkit to make and send for :site.|[2,*] The file with this mail lists :count toolkits to make and send for :site.', $count, ['count' => $count, 'site' => $siteTitle]) !!}

{!! __('Each line is one parcel: the order number, the address and the number of pieces.') !!}

{!! __('Please send the order numbers and the tracking codes back to the person who asked you. Delete the file when the parcels are sent.') !!}
