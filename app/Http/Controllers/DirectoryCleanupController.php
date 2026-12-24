<?php
namespace App\Http\Controllers;
use App\Console\WorkerWake;
use App\Models\HostingAccount;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
class DirectoryCleanupController extends Controller
{
    private function authorizeAdmin(Request $request): void {abort_unless($request->user()?->is_admin && $request->user()->is_active,403);}
    public function index(Request $request) {
        $this->authorizeAdmin($request);
        $accounts=HostingAccount::orderBy('username')->get(['id','username']);
        return response()->view('directory-cleanup',compact('accounts'))->header('Cache-Control','no-store, private');
    }
    public function store(Request $request) {
        $this->authorizeAdmin($request);
        $data=$request->validate(['mode'=>['required',Rule::in(['scan','delete','archive_retry'])],'account'=>['exclude_unless:mode,scan','nullable','integer','min:1','exists:hosting_accounts,id'],'scan'=>['exclude_if:mode,scan','required','integer','min:1'],'key'=>['exclude_if:mode,scan','required','string','regex:/\A[a-f0-9]{64}\z/'],'confirmation'=>['exclude_if:mode,scan','required',Rule::in(['DELETE'])],'acknowledge'=>['exclude_if:mode,scan','accepted']]);
        $payload=['mode'=>$data['mode']];
        if($data['mode']==='scan') {if(!empty($data['account']))$payload['account']=(int)$data['account'];}
        else {
            $row=DB::table('server_settings_operations')->where('id',$data['scan'])->where('requested_by',$request->user()->id)->where('action','directory_cleanup')->where('status','succeeded')->where('finished_at','>=',now()->subMinutes(15))->first();
            abort_unless($row && data_get(json_decode($row->payload,true),'mode')==='scan',404);
            $payload += ['scan'=>(int)$data['scan'],'key'=>$data['key'],'confirmation'=>'DELETE','acknowledge'=>true];
        }
        $id=DB::transaction(function()use($request,$payload){
            DB::table('server_settings_states')->insertOrIgnore(['id'=>1,'facts'=>'{}','checked_at'=>now()->subMinutes(5)]);
            DB::table('server_settings_states')->where('id',1)->lockForUpdate()->first();
            if(DB::table('server_settings_operations')->whereIn('status',['queued','running'])->exists())throw ValidationException::withMessages(['mode'=>'Another server operation is pending. Wait for it to finish.']);
            WorkerWake::afterCommit('server-settings');
            return DB::table('server_settings_operations')->insertGetId(['requested_by'=>$request->user()->id,'action'=>'directory_cleanup','payload'=>json_encode($payload,JSON_THROW_ON_ERROR),'status'=>'queued','stage'=>'queued','message'=>'Waiting for directory cleanup worker.','created_at'=>now(),'updated_at'=>now()]);
        });
        return response()->json(['progress_url'=>route('admin.directory-cleanup.progress',$id,absolute:false)],202);
    }
    public function progress(Request $request,int $operation) {
        $this->authorizeAdmin($request);
        $row=DB::table('server_settings_operations')->where('id',$operation)->where('requested_by',$request->user()->id)->where('action','directory_cleanup')->first(['id','status','stage','message','result']);abort_unless($row,404);
        $row->result=json_decode($row->result ?? 'null',true);
        return response()->json($row)->header('Cache-Control','no-store, private');
    }
}
