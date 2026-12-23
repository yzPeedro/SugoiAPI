<?php

namespace App;

use App\\Providers\\AnimeFireProvider;
use Symfony\\Bundle\\FrameworkBundle\\Kernel\\MicroKernelTrait;
use Symfony\\Component\\HttpKernel\\Kernel as BaseKernel;

class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    public const PROVIDERS = [
        'animefire' => AnimeFireProvider::class,
    ];
}
