<?php

namespace App\Services\VendorSettings;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * A site settings page's own save rules, run on a change Vendora CRM sent
 * (Vendora Settings Link, contract §1, wave 3): the page's FormRequest is built
 * with the body the site's own page would send, then its preparation, rules,
 * messages, attribute names and after-hooks run exactly as on the site. Only
 * its authorize() is skipped: the settings token stands for the site's Super
 * Admin, who issued it.
 */
final class SiteRules
{
    /**
     * @template T of FormRequest
     *
     * @param  class-string<T>  $formClass
     * @param  array<string, mixed>  $data  the request body
     * @return T the form, its validator run and set (`$form->validator()` errors, `$form->validated()`)
     */
    public static function run(string $formClass, array $data): FormRequest
    {
        $form = $formClass::create('/', 'PUT', $data);
        $form->setContainer(app())->setRedirector(app('redirect'));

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
