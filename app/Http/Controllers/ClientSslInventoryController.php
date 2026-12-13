<?php
namespace App\Http\Controllers;
use App\Console\WorkerWake;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
class ClientSslInventoryController extends Controller
{
    private function authorizeClient(Request $r): void {abort_unless($r->user()?->is_active && !$r->user()->is_admin && $r->user()->clientAccounts()->exists(),403);}
    public function store(Request $r){
        $this->authorizeClient($r);
        $id=DB::transaction(function()use($r){
            DB::table('server_settings_states')->insertOrIgnore(['id'=>1,'facts'=>'{}','checked_at'=>now()->subMinutes(5)]);DB::table('server_settings_states')->where('id',1)->lockForUpdate()->first();
            if(DB::table('server_settings_operations')->whereIn('status',['queued','running'])->exists())throw ValidationException::withMessages(['refresh'=>'Another server operation is pending. Retry after it finishes.']);
            WorkerWake::afterCommit('server-settings');
            return DB::table('server_settings_operations')->insertGetId(['action'=>'client_ssl_inventory','requested_by'=>$r->user()->id,'payload'=>'{}','status'=>'queued','stage'=>'queued','message'=>'Waiting to refresh certificate metadata.','created_at'=>now(),'updated_at'=>now()]);
        });return response()->json(['progress_url'=>route('client.ssl-inventory.progress',$id,absolute:false)],202);
    }
    public function progress(Request $r,int $operation){
        $this->authorizeClient($r);$row=DB::table('server_settings_operations')->where('id',$operation)->where('action','client_ssl_inventory')->where('requested_by',$r->user()->id)->first(['status']);abort_unless($row,404);
        $done=in_array($row->status,['succeeded','failed'],true);
        return response()->json(['status'=>$row->status,'done'=>$done,'failed'=>$row->status==='failed','message'=>$row->status==='succeeded'?'Certificate inventory refreshed.':($row->status==='failed'?'Certificate refresh failed. Ask your administrator to review the operation.':'Reading certificate metadata…')])->header('Cache-Control','no-store, private');
    }
}
