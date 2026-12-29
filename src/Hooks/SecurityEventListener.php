<?php

namespace Laraowl\Client\Hooks;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Events\CurrentDeviceLogout;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\OtherDeviceLogout;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Laraowl\Client\Core;
use Laraowl\Client\State\CommandState;
use Laraowl\Client\State\RequestState;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Throwable;
use WeakMap;

use function config;
use function is_string;
use function preg_match;
use function str_contains;
use function strlen;

/** @internal */
final class SecurityEventListener
{
    /** @var WeakMap<object, bool> */
    private WeakMap $seen;

    /** @param Core<RequestState|CommandState> $core */
    public function __construct(private Core $core)
    {
        $this->seen = new WeakMap;
    }

    private function duplicate(object $event): bool
    {
        if (isset($this->seen[$event])) {
            return true;
        }
        $this->seen[$event] = true;

        return false;
    }

    private function exposed(RequestHandled $event): bool
    {
        $token = config('laraowl.token');
        if (! is_string($token) || ! preg_match('/^owl_ing_[a-zA-Z0-9]{48}$/D', $token)) {
            return false;
        }
        $remaining = 16384;
        foreach ($event->response->headers->allPreserveCaseWithoutCookies() as $values) {
            foreach ($values as $value) {
                if (! is_string($value)) {
                    continue;
                }
                $remaining -= strlen($value);
                if ($remaining < 0) {
                    return false;
                }
                if (str_contains($value, $token)) {
                    return true;
                }
            }
        }

        return false;
    }

    public function register(Dispatcher $events): void
    {
        foreach ([
            Login::class => 'auth.login_success',
            Failed::class => 'auth.login_failed',
            Lockout::class => 'auth.lockout',
            PasswordReset::class => 'auth.password_reset',
            Logout::class => 'session.invalidated',
            CurrentDeviceLogout::class => 'session.invalidated',
            OtherDeviceLogout::class => 'session.invalidated',
            'Laravel\Fortify\Events\TwoFactorAuthenticationFailed' => 'auth.mfa_failed',
        ] as $event => $name) {
            $events->listen($event, function (object $event) use ($name): void {
                // Failed can have no resolved user. Never inspect the supplied credentials.
                $user = $event->user ?? null;
                if ($name === 'session.invalidated' && (! ($user instanceof Authenticatable) || $this->duplicate($event))) {
                    return;
                }
                $this->core->securityEvent($name, $user instanceof Authenticatable ? $user : null);
            });
        }

        $events->listen([
            'Spatie\Permission\Events\RoleAttached',
            'Spatie\Permission\Events\RoleDetached',
            'Spatie\Permission\Events\PermissionAttached',
            'Spatie\Permission\Events\PermissionDetached',
        ], function (object $event): void {
            $model = $event->model ?? null;
            if ($model instanceof Authenticatable && ! $this->duplicate($event)) {
                $this->core->securityEvent('user.permission_changed', $model);
            }
        });

        $detect = (bool) config('laraowl.privacy.detect_token_exposure', false);
        $events->listen(RequestHandled::class, function (RequestHandled $event) use ($detect): void {
            if ($detect && $this->exposed($event) && ! $this->duplicate($event)) {
                $this->core->securityEvent('response.sensitive_data');
            }
            // Policy checks that merely control visibility of UI elements are routine.
            $exception = $event->response->exception ?? null;
            if ($exception instanceof AuthorizationException || $exception instanceof AccessDeniedHttpException
                || ($exception instanceof Throwable && $exception->getPrevious() instanceof AuthorizationException)) {
                if (! $this->duplicate($event->response)) {
                    $this->core->securityEvent('authorization.denied');
                }
            } elseif ($event->response->getStatusCode() === 429 && ! $this->duplicate($event->response)) {
                $this->core->securityEvent('api.rate_limited');
            }
        });
    }
}
