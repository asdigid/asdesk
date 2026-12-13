<?php

namespace App\Http\Controllers;

use App\AdminAppearance;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

class AdminAppearanceController extends Controller
{
    public function update(Request $request): RedirectResponse|Response
    {
        $required = $request->expectsJson() ? 'sometimes' : 'required';
        $preferences = $request->validateWithBag('adminAppearance', [
            'admin_theme' => [$required, 'string', Rule::in(AdminAppearance::THEMES)],
            'admin_language' => [$required, 'string', Rule::in(AdminAppearance::LANGUAGES)],
        ]);

        $request->user()->forceFill($preferences)->save();

        if ($request->expectsJson()) {
            return response()->noContent();
        }

        return redirect()->route('admin.asdig-settings.index', ['section' => 'themes-languages'])
            ->with('asdig_appearance_saved', true);
    }
}
