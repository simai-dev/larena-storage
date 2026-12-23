<?php

declare(strict_types=1);

namespace Larena\Storage\Admin\Http\Exceptions;

use Illuminate\Container\Container;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/** A 403 to a request without a signed-in person, said in words of the person's language and never as a code. */
final class StorageSignedOut extends AccessDeniedHttpException
{
    public function __construct()
    {
        $container = Container::getInstance();
        $key = 'larena-storage::admin.section.signed_out';
        $text = $container->bound('translator') ? $container->make('translator')->get($key) : null;

        parent::__construct(is_string($text) && $text !== $key ? $text : 'You are not signed in to the admin. Sign in and try again.');
    }
}
