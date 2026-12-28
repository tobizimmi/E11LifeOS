<?php

namespace App\Http\Controllers;

use App\Support\Collections\PublicForms;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The form of a collection for people without an account (link with a random token). It shows nothing
 * of the collection but the names of the chosen fields.
 */
class PublicFormController extends Controller
{
    public function show(Request $request, string $token): Response
    {
        $form = PublicForms::find($token);
        $sent = $request->session()->pull('form_sent') === true;

        return response()->view('collections.form', [
            'form' => $form,
            'fields' => $form ? PublicForms::fields($form) : collect(),
            'sent' => $sent,
        ], $form || $sent ? 200 : 404)->header('Cache-Control', 'no-store, private');
    }

    public function store(Request $request, string $token): RedirectResponse
    {
        $form = PublicForms::find($token) ?? abort(404);

        // Only programs fill the hidden field: they are told that it worked, and nothing is stored.
        if (blank($request->input('website'))) {
            PublicForms::submit($form, $request->only(['title', 'values']));
        }

        return redirect()->route('collections.form', $token)->with('form_sent', true);
    }
}
