<?php

namespace App\Services\VendorSettings;

use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * A site settings page's own save rules, run on a change Vendora CRM sent
 * (Vendora Settings Link, contract §1, wave 3): the page's FormRequest is built
 * with the body the site's own page would send, signed in as the user the
 * change is made as (the site's primary super admin, contract §8). Its
 * authorize(), preparation, rules, messages, attribute names and after-hooks
 * then run exactly as on the site.
 */
final class SiteRules
{
    /**
     * @template T of FormRequest
     *
     * @param  class-string<T>  $formClass
     * @param  array<string, mixed>  $data  the request body
     * @return T|null the form, its validator run and set (`$form->validator()` errors, `$form->validated()`), or null when its own authorize() refuses `$as`
     */
    public static function run(string $formClass, array $data, User $as): ?FormRequest
    {
        $form = $formClass::create('/', 'PUT', $data);
        $form->setContainer(app())->setRedirector(app('redirect'));
        $form->setUserResolver(fn (): User => $as);

        try {
            if (! $form->authorize()) {
                return null;
            }
        } catch (AuthorizationException|HttpExceptionInterface) {
            return null;
        }

        (function (): void {
            $this->prepareForValidation();
            $this->getValidatorInstance()->passes();
        })->call($form);

        return $form;
    }

    /** The validator a run() form holds. */
    public static function validator(FormRequest $form): Validator
    {
        return (fn (): Validator => $this->getValidatorInstance())->call($form);
    }
}
