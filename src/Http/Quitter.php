<?php

namespace PhacoShare\Laravel\Http;

use PhacoShare\Laravel\PhacoShare;

/** L'invité quitte. <form method="post" action="{{ route('phacoshare.quitter') }}">@csrf ... */
final class Quitter
{
    public function __invoke(PhacoShare $phaco)
    {
        $phaco->quitter();

        return redirect('/');
    }
}
