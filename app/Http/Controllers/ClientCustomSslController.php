<?php
namespace App\Http\Controllers;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
class ClientCustomSslController extends Controller
{
    private function target(Request $request, string $target): string
    {
        abort_unless($request->user()?->is_active && ! $request->user()->is_admin, 403);
        abort_unless(preg_match('/\A(account|site)-([1-9][0-9]*)\z/', $target, $m), 404);
        $accounts = $request->user()->clientAccounts()->whereIn('status', ['active','ssl_pending']);
        if ($m[1] === 'account') {
            return $accounts->findOrFail((int)$m[2])->primary_domain;
        }
        return \App\Models\HostingDomain::whereIn('hosting_account_id', $accounts->select('id'))
            ->whereIn('kind', ['addon','subdomain'])->whereIn('status', ['active','ssl_pending','dns_pending'])
            ->findOrFail((int)$m[2])->name;
    }
    private function reference(Request $request, int $id, string $action): object
    {
        return DB::table('server_settings_operations')->where('id',$id)->where('requested_by',$request->user()->id)
            ->where('action',$action)->where('status','succeeded')->firstOrFail();
    }
    public function store(Request $request)
    {
        $input = $request->validate(['action'=>'required|in:ssl_generate,ssl_preview,ssl_install', 'target'=>'required|string|max:40']);
        $name = $this->target($request,$input['target']);
        if ($input['action'] === 'ssl_generate') {
            $request->merge(['hostname'=>$name]);
        } elseif ($input['action'] === 'ssl_preview') {
            $request->validate(['generated'=>'required|integer|min:1','source'=>'required|in:generated']);
            $row = $this->reference($request,(int)$request->input('generated'),'ssl_generate');
            $payload = json_decode($row->payload,true);
            abort_unless(($payload['hostname'] ?? '') === $name,404);
        } else {
            $request->validate(['review'=>'required|integer|min:1']);
            $row = $this->reference($request,(int)$request->input('review'),'ssl_preview');
            $payload = json_decode($row->payload,true);
            abort_unless(($payload['target'] ?? '') === $input['target'] && ($payload['source'] ?? '') === 'generated',404);
            $generated = $this->reference($request,(int)($payload['generated'] ?? 0),'ssl_generate');
            abort_unless((json_decode($generated->payload,true)['hostname'] ?? '') === $name,404);
        }
        $response = app(SslCertificatesController::class)->store($request);
        $data = $response->getData(true);
        $id = basename($data['progress_url']);
        $data['progress_url'] = route('client.custom-ssl.progress', $id, absolute:false);
        return response()->json($data,202)->header('Cache-Control','no-store, private');
    }
    public function progress(Request $request, int $operation)
    {
        abort_unless($request->user()?->is_active && ! $request->user()->is_admin,403);
        $row = DB::table('server_settings_operations')->where('id',$operation)->where('requested_by',$request->user()->id)
            ->whereIn('action',['ssl_generate','ssl_preview','ssl_install'])->firstOrFail();
        $payload = json_decode($row->payload,true);
        if ($row->action === 'ssl_install') {
            $ref = $this->reference($request,(int)$payload['review'],'ssl_preview');
            $payload = json_decode($ref->payload,true);
        }
        if (isset($payload['target'])) { $this->target($request,$payload['target']); }
        else {
            $owned = $request->user()->clientAccounts()->whereIn('status',['active','ssl_pending']);
            $names = $owned->pluck('primary_domain')->all();
            $names = array_merge($names,\App\Models\HostingDomain::whereIn('hosting_account_id',$owned->select('id'))->whereIn('status',['active','ssl_pending','dns_pending'])->pluck('name')->all());
            abort_unless(in_array($payload['hostname'] ?? '',$names,true),404);
        }
        $result = json_decode($row->result ?? '{}',true);
        return response()->json(['id'=>$row->id,'status'=>$row->status,'stage'=>$row->stage,
            'message'=>$row->status === 'failed' ? 'Certificate operation failed. Ask your administrator to review operation #'.$row->id.'.' : 'Certificate operation '.$row->status.'.',
            'pem'=>$row->action === 'ssl_generate' && $row->status === 'succeeded' ? ($result['pem'] ?? '') : ''])
            ->header('Cache-Control','no-store, private');
    }
}
