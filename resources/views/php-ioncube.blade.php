<div id="ioncube-workspace" data-store="{{ route('admin.php-ioncube.store',absolute:false) }}" data-csrf="{{ csrf_token() }}" class="mt-5 rounded-xl border border-blue-100 bg-blue-50 p-5">
<h2 class="font-semibold">ionCube Loader</h2>
<p class="mt-2 text-sm text-slate-600">Install for the PHP runtime selected above. Supports managed, active AlmaLinux 9 runtimes on x86-64 or ARM64 with 64-bit non-thread-safe PHP. Compatibility and the matching binary are checked during review.</p>
<p class="mt-2 text-xs leading-6 text-slate-500">The official archive is downloaded over HTTPS and the reviewed binary is pinned by SHA-256. A separate vendor signature is not verified. Existing ionCube installations and custom Zend load ordering are preserved; automatic upgrades and repairs are not included.</p>
<p id="ioncube-status" role="status" class="mt-3 text-sm"></p><p id="ioncube-error" role="alert" class="mt-3 text-sm text-red-800" hidden></p>
<button id="ioncube-review" type="button" class="mt-3 rounded-lg border border-blue-200 bg-white px-4 py-2 text-sm text-blue-700">Review ionCube Installation</button>
<dialog id="ioncube-dialog" style="margin:auto" class="w-full max-w-3xl rounded-xl bg-white p-6" aria-labelledby="ioncube-title"><form id="ioncube-confirm" class="space-y-4">
<h2 id="ioncube-title" class="text-lg font-semibold">Review ionCube Loader installation</h2>
<dl id="ioncube-details" class="space-y-3 break-words text-sm" style="max-height:300px;overflow:auto"></dl>
<p class="text-sm text-amber-800">Installation loads vendor native code into PHP and reloads the selected FPM service. PHP 8.4 may also serve this panel. A failed verification rolls back only the files created by this installation; test encoded applications separately.</p>
<label class="block text-sm">Type INSTALL<input id="ioncube-confirmation" required pattern="INSTALL" autocomplete="off" class="mt-1 block rounded-lg border p-2"></label>
<label class="flex gap-2 text-sm"><input id="ioncube-license" type="checkbox" required><span>I accept the <a href="https://www.ioncube.com/legal/loaders/eula/" target="_blank" rel="noopener noreferrer" class="text-blue-700 underline">ionCube Loader license</a>.</span></label>
<label class="flex gap-2 text-sm"><input id="ioncube-ack" type="checkbox" required>I authorize installing these reviewed bytes and reloading this PHP runtime.</label>
<div class="flex justify-end gap-3"><button id="ioncube-cancel" type="button" class="rounded-lg border px-4 py-2 text-sm">Back to Extensions</button><button id="ioncube-install" class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white">Install ionCube Loader</button></div>
</form></dialog>
</div>
