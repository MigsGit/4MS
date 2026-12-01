<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Requests\ManFileRequest;
use App\Http\Requests\ManRequest;
use App\Interfaces\CommonInterface;
use App\Interfaces\EmailInterface;
use App\Interfaces\ResourceInterface;
use App\Models\DropdownMasterDetail;
use App\Models\Ecr;
use App\Models\EcrDetail;
use App\Models\Man;
use App\Models\ManApproval;
use App\Models\ManChecklist;
use App\Models\ManDetail;
use App\Models\RapidxUser;
use App\Models\SpecialInspection;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class ManController extends Controller
{
    protected $resourceInterface;
    protected $commonInterface;
    protected $emailInterface;
    public function __construct(
        ResourceInterface $resourceInterface,
        CommonInterface $commonInterface,
        EmailInterface $emailInterface
    ) {
        $this->resourceInterface = $resourceInterface;
        $this->commonInterface = $commonInterface;
        $this->emailInterface = $emailInterface;
    }
    public function saveMan(Request $request,ManRequest $manRequest){
        try {
            date_default_timezone_set('Asia/Manila');
            DB::beginTransaction();
            $manDetailModel = ManDetail::class;
            $manModel = Man::class;
            $ecrsId = $request->ecrs_id;
            $manRequestValidated = $manRequest->validated();
            if ( filled($request->man_id)){ //Edit

                $trnrCount = $manModel::where('approval_status','TRNR')->exists();
                $lqcCount = $manModel::where('approval_status','LQCSUP')->exists();
                if($trnrCount){
                    $manRequestValidated['trainer_sample_size'] = $request->trainer_sample_size;
                    $manRequestValidated['trainer_result'] = $request->trainer_result;
                }
                if($lqcCount){
                    $manRequestValidated['lqc_sample_size'] = $request->lqc_sample_size;
                    $manRequestValidated['lqc_result'] = $request->lqc_result;
                }
                $manRequestValidated['process_change_factor'] = $request->process_change_factor;
                $conditions = [
                    'id' => $request->man_id
                ];
                $this->resourceInterface->updateConditions($manDetailModel,$conditions,$manRequestValidated);
            }else{ //Add
                $man =  $this->resourceInterface->create($manDetailModel,$manRequestValidated);
            }
            $manApprovalTypes = [
                'RUP' => session('rapidx_user_id'),
                'TRNR' => $request->trainer,
                'LQCSUP' => $request->lqc_supervisor,
                'CHCK' => session('rapidx_user_id'), //Checklist Update
            ];
            $manApprovalRequestCtr = 0; //assigned counter
            $manApprovalRequest = collect($manApprovalTypes)->flatMap(function ($users,$approval_status) use ($request,&$manApprovalRequestCtr,$ecrsId){
                    return collect($users)->map(function ($userId) use ($request,$approval_status,&$manApprovalRequestCtr,$ecrsId){
                        return [
                            'ecrs_id' =>  $ecrsId,
                            'rapidx_user_id' => $userId == 0 ? NULL : $userId,
                            'approval_status' => $approval_status,
                            'remarks' => $request->remarks,
                            'created_at' => now(),
                        ];
                    });

            })->toArray();
            // $manDetailCount = ManDetail::where('ecrs_id', $ecrsId)
            // ->whereNull('deleted_at')
            // ->count();
            $manApprovalCount = ManApproval::where('ecrs_id',$ecrsId)
            ->whereNotNull('rapidx_user_id')
            ->count();
            if($request->is_update_man_approver === 'YES' || $manApprovalCount  <= 1){
                // return 'true';
                Man::where('ecrs_id', $ecrsId)
                ->update([
                    'approval_status' => 'RUP',
                    'status' => 'RUP',
                ]);
                ManApproval::where('ecrs_id',$ecrsId)
                ->whereNull('deleted_at')
                ->delete();
                ManApproval::insert($manApprovalRequest);
                $manApproval =  ManApproval::whereNotNull('rapidx_user_id')
                ->where('ecrs_id', $ecrsId)
                ->first();
                if ($manApproval) {
                    $manApproval->update(['status' => 'PEN']);
                    Man::where('ecrs_id', $ecrsId)->first()
                    ->update([
                        'approval_status' => 'RUP',
                        'status' => 'RUP',
                    ]);
                }
            }
            DB::commit();
            return response()->json(['is_success' => 'true']);
        } catch (Exception $e) {
            DB::rollback();
            throw $e;

        }
    }
    public function saveManApproval(Request $request){
        try {
            date_default_timezone_set('Asia/Manila');
            DB::beginTransaction();
            $ecrsId = $request->selectedId; //ECRS ID
            //Get Current Ecr Approval is equal to Current Session
            $manApprovalCurrent = ManApproval::where('ecrs_id',$ecrsId)
            ->whereNotNull('rapidx_user_id')
            ->where('status','PEN')
            ->first();
            $manCurrent = Man::where('ecrs_id',$ecrsId)->first();
            $ecrDetails= Ecr::where('id',$manCurrent->ecrs_id)->get();
            $requestedBy= $this->emailInterface->getEmailByRapidxUserId($ecrDetails[0]->created_by ?? '');

            // $requestedBy = $this->emailInterface->getEmailByRapidxUserId( session('rapidx_user_id'));

            if($manApprovalCurrent->rapidx_user_id != session('rapidx_user_id')){
                return response()->json(['isSuccess' => 'false','msg' => 'You are not the current approver !'],500);
            }
            //Update the man Approval Status
            $manApprovalCurrent->update([
                'status' => $request->status,
                'remarks' => $request->remarks,
            ]);
            if($request->status === 'APP'){
                if($manApprovalCurrent->approval_status === 'RUP'){
                    // return  $qcInspectorOperator = ManDetail::where('ecrs_id',$ecrsId)
                    // ->whereNotNull('qc_inspector_operator')
                    // ->get();
                    // collect($qcInspectorOperator)->map(function($items) use ($ecrsId){
                    //     ManApproval::where('ecrs_id',$ecrsId)
                    //     ->where('approval_status','RUP')
                    //     ->whereNotNull('rapidx_user_id')
                    //     ->update([
                    //         'rapidx_user_id' => $items->qc_inspector_operator,
                    //     ]);
                    // });
                    $isManRequirementsComplete = $this->isManRequirementsComplete($ecrsId);
                    if(  $isManRequirementsComplete['isSuccess'] === 'false'){
                        return response()->json(['isSuccess' => 'false','msg' => $isManRequirementsComplete['msg'] ],500);
                    }
                }
                if($manApprovalCurrent->approval_status === 'TRNR'){
                    $isManRequirementsComplete = $this->isTrainerManRequirementsComplete($ecrsId);
                    if(  $isManRequirementsComplete['isSuccess'] === 'false'){
                        return response()->json(['isSuccess' => 'false','msg' => $isManRequirementsComplete['msg'] ],500);
                    }
                }
                if($manApprovalCurrent->approval_status === 'LQCSUP'){
                    $isManRequirementsComplete = $this->isLqcManRequirementsComplete($ecrsId);
                    if(  $isManRequirementsComplete['isSuccess'] === 'false'){
                        return response()->json(['isSuccess' => 'false','msg' => $isManRequirementsComplete['msg'] ],500);
                    }
                }
                if($manApprovalCurrent->approval_status === 'CHCK'){
                    $isManRequirementsComplete = $this->isChecklistManRequirementsComplete($ecrsId);
                    if(  $isManRequirementsComplete['isSuccess'] === 'false'){
                        return response()->json(['isSuccess' => 'false','msg' => $isManRequirementsComplete['msg'] ],500);
                    }
                }
            }
            //Get the ECR Approval Status & Id, Update the Approval Status as PENDING
            $manApproval = ManApproval::where('ecrs_id',$ecrsId)
            ->whereNotNull('rapidx_user_id')
            ->where('status','-')
            ->limit(1)
            ->get();
            //DISAPPROVED ECR
            if($request->status === "DIS"){
                $conditions = [
                    'ecrs_id' => $ecrsId,
                ];
                $requestValidated = [
                    'status' => 'DIS',
                    'approval_status' => 'DIS', //Repeat the status
                ];
                 $this->resourceInterface->updateConditions(Man::class,$conditions,$requestValidated);
                //Send DISAPPROVED Email to Requestor
                $to = $requestedBy['email'] ?? '';
                $currentSession = $this->emailInterface->getEmailByRapidxUserId( session('rapidx_user_id'));
                $from = $currentSession['email'] ??'';
                $from_name = "4M Change Control Management System";
                $subject = "DISAPPROVED: MAN (4M CMS)";
                $header = "Your MAN 4M has been DISAPPROVED";
                $msg = $this->emailInterface->ecrEmailMsgByCategoryHeader($ecrsId,$header);
                //Array Send Email
                $emailData = [
                    "to" =>$to,
                    "cc" =>"",
                    "bcc" =>"mclegaspi@pricon.ph,rdahorro@pricon.ph,jggabuat@pricon.ph",
                    "from" => $from,
                    "from_name" => $from_name ?? "4M Change Control Management System",
                    "subject" =>$subject,
                    "message" =>  $msg,
                    "attachment_filename" => "",
                    "attachment" => "",
                    "send_date_time" => now(),
                    "date_time_sent" => "",
                    "date_created" => now(),
                    "created_by" => session('rapidx_username'),
                    "system_name" => "rapidx_4M",
                ];
                DB::commit();
                $this->emailInterface->sendEmail($emailData);
                return response()->json(['isSuccess' => 'true']);
            }
            if ( count($manApproval) === 0){
                //nmodify //
               $specialInspection = $this->resourceInterface->readCustomEloquent(SpecialInspection::class,[],[],[
                    'ecrs_id' =>  $manCurrent->ecrs_id
                ])
                ->where('lqc_section_head', '!=',0)
                ->get(['lqc_section_head']);
                if(count($specialInspection) === 0){
                    return response()->json(['isSuccess' => 'false','msg' => 'Please input the LQC Section Head to the Special Inspection' ],500);
                }
                $manApprovalRequest =  [
                    'ecrs_id' =>  $ecrsId,
                    'rapidx_user_id' => $specialInspection[0]['lqc_section_head'] ?? NULL,
                    'approval_status' => 'QCSECHEAD',
                    'status' => 'PEN',
                    'created_at' => now(),
                ];
                if($manApprovalCurrent['approval_status'] != 'QCSECHEAD'){
                    ManApproval::insert($manApprovalRequest);
                    //Send For Approval Email
                    $to = $currentApproval['email'] ?? '';
                    $from = 'issinfoservice@pricon.ph';
                    $subject = "FOR APPROVAL: MAN (4M)";
                    $from_name = "4M Change Control Management System";
                    $msg = $this->emailInterface->ecrEmailMsgByCategory($ecrsId,'MAN');
                     //Update the ECR Approval Status
                    $manConditions = [
                        'ecrs_id' => $ecrsId,
                    ];
                    $manValidated = [
                        'approval_status' => 'QCSECHEAD',
                    ];
                    $this->resourceInterface->updateConditions(Man::class,$manConditions,$manValidated);
                }else{
                    $manConditions = [
                        'ecrs_id' => $ecrsId,
                    ];
                    $manValidated = [
                        'status' => 'PMIAPP',
                        'approval_status' => 'EXQC',
                    ];
                    $this->resourceInterface->updateConditions(Man::class,$manConditions,$manValidated);
                    //Send APPROVED Email to Requestor jdpatriarca cbcoracero
                    $to = $requestedBy['email'] ?? '';
                    $currentSession = $this->emailInterface->getEmailByRapidxUserId( session('rapidx_user_id'));
                    $from = 'issinfoservice@pricon.ph';
                    $from_name = "4M Change Control Management System";
                    $subject = "APPROVED: MAN (4M CMS)";
                    $header = "Your MAN 4M  has been APPROVED";
                    $msg = $this->emailInterface->ecrEmailMsgByCategoryHeader($manCurrent->ecrs_id,$header);
                }
            }
            if ( count($manApproval) != 0){
                $currentApproval = $this->emailInterface->getEmailByRapidxUserId($manApproval[0]->rapidx_user_id);
                $manApprovalValidated = [
                    'status' => 'PEN',
                    'remarks' => $request->remarks,
                ];
                $manApprovalConditions = [
                    'id' => $manApproval[0]->id,
                ];
                $this->resourceInterface->updateConditions(ManApproval::class,$manApprovalConditions,$manApprovalValidated);
                //Update the ECR Approval Status
                $manConditions = [
                    'ecrs_id' => $ecrsId,
                ];
                $manValidated = [
                    'status' => 'FORAPP',
                    'approval_status' => $manApproval[0]->approval_status,
                ];
                $this->resourceInterface->updateConditions(Man::class,$manConditions,$manValidated);

                //Send Approval Email
                $to = $currentApproval['email'] ?? '';
                $from = 'issinfoservice@pricon.ph';
                $subject = "FOR APPROVAL: MAN (4M)";
                $from_name = "4M Change Control Management System";
                $msg = $this->emailInterface->ecrEmailMsgByCategory($ecrsId,'MAN');
            }
            $emailData = [
                "to" =>$to,
                "cc" =>"",
                "bcc" =>"mclegaspi@pricon.ph,rdahorro@pricon.ph,jggabuat@pricon.ph",
                "from" => $from,
                "from_name" => $from_name ?? "4M Change Control Management System",
                "subject" =>$subject,
                "message" =>  $msg,
                "attachment_filename" => "",
                "attachment" => "",
                "send_date_time" => now(),
                "date_time_sent" => "",
                "date_created" => now(),
                "created_by" => session('rapidx_username'),
                "system_name" => "rapidx_4M",
            ];
            DB::commit();
            $this->emailInterface->sendEmail($emailData);
            return response()->json(['isSuccess' => 'true']);
        } catch (Exception $e) {
            DB::rollback();
            throw $e;
        }
    }
    public function getManRefByEcrsId(Request $request){
        try {
            $ecrsId = decrypt($request->ecrsId);
            $conditions = [
                'ecrs_id' => $ecrsId,
            ];
            $data = $this->resourceInterface->readCustomEloquent(Man::class,[],[],$conditions);
            $manRefByEcrsId = $data
            ->first([
                'id',
                'ecrs_id',
                'original_filename',
            ]);
            return response()->json([
                'isSuccess' => 'true',
                'originalFilename'=> explode(' | ',$manRefByEcrsId->original_filename),
                'ecrsId'=> encrypt($manRefByEcrsId->ecrs_id),
            ]);
        } catch (Exception $e) {
            throw $e;
        }
    }
    // public function getManRefByEcrsId(Request $request){
    //     try {
    //         $ecrsId = $request->ecrsId;
    //         $conditions = [
    //             'ecrs_id' => $ecrsId,
    //         ];
    //         $data = $this->resourceInterface->readCustomEloquent(Man::class,[],[],$conditions);
    //         $manRefByEcrsId = $data
    //         ->first([
    //             'id',
    //             'ecrs_id',
    //             'original_filename',
    //         ]);
    //         return response()->json([
    //             'isSuccess' => 'true',
    //             'originalFilename'=> explode(' | ',$manRefByEcrsId->original_filename),
    //             'ecrsId'=> encrypt($manRefByEcrsId->ecrs_id),
    //         ]);
    //     } catch (Exception $e) {
    //         throw $e;
    //     }
    // }
   public function viewManRefByEcrsId(Request $request){
        try {
            $ecrsId = decrypt($request->ecrsId);
            $conditions = [
                'ecrs_id' => $ecrsId,
            ];
           $data = $this->resourceInterface->readCustomEloquent(Man::class,[],[],$conditions);
            $manRefByEcrsId = $data
            ->first([
                'filtered_document_name',
                'original_filename',
            ]);
            if(filled($manRefByEcrsId)){
                $arrFilteredDocumentName = explode(' | ' ,$manRefByEcrsId->filtered_document_name);
                 $arrOrigDocumentName = explode(' | ' ,$manRefByEcrsId->original_filename);

                $selectedFilteredDocumentName =  $arrFilteredDocumentName[$request->index];
                $arrOrigDocumentName =  $arrOrigDocumentName[$request->index];

                $filePathWithEcrsId ="man"."/".$ecrsId."/".$selectedFilteredDocumentName;

                $pdfPathStoragePath = storage_path("app/public/".$filePathWithEcrsId.""); //
                $pdfPath = "public/".$filePathWithEcrsId.""; //

                if (Storage::exists($pdfPath)) {
                    return response()->download($pdfPathStoragePath, $arrOrigDocumentName, [
                        'Content-Type' => 'application/vnd.ms-excel', // Optional: Set appropriate MIME type
                    ]);
                }
                return response()->json(['is_success' => 'false','msg'=>'File not Found!'],500);
            }
        } catch (Exception $e) {
            throw $e;
        }
   }
    public function uploadManRef(ManFileRequest $manFileRequest){
        try {
            // return $manFileRequest->validated();
            date_default_timezone_set('Asia/Manila');
            DB::beginTransaction();
            if($manFileRequest->hasfile('man_ref') ){
                $arrUploadFile = $this->commonInterface->uploadFile($manFileRequest->man_ref,$manFileRequest->ecrsId,'man');
                $impOriginalFilename = implode(' | ',$arrUploadFile['arr_original_filename']);
                $impFilteredDocumentName = implode(' | ',$arrUploadFile['arr_filtered_document_name']);

                $conditions = [
                   'ecrs_id' =>  $manFileRequest->ecrsId
                ];
                // return 'true';getManRefByEcrsId
                $manRequestValidated['original_filename'] = $impOriginalFilename;
                $manRequestValidated['filtered_document_name'] = $impFilteredDocumentName;
                $this->resourceInterface->updateConditions(Man::class,$conditions,$manRequestValidated);
            }
            DB::commit();
            return response()->json(['is_success' => 'true']);
        } catch (Exception $e) {
            DB::rollback();
            throw $e;
        }
    }
    public function loadEcrManByStatus(Request $request){
        $adminAccess = $request->adminAccess;
        // Parse status parameter: accept single value or comma-separated list
        $statusArray = [];
        if ($request->filled('status')) {
            if (is_array($request->status)) {
                $statusArray = $request->status;
            } else {
                $statusArray = array_filter(explode(',', $request->status));
            }
        }
        $data = [];
        $relations = [
            'man_detail.man_approvals_pending',
            'man_detail',
            'rapidx_user_created_by',
            'ecr_detail.dropdown_master_detail_description_of_change',
            'ecr_detail.dropdown_master_detail_reason_of_change',
        ];
        $conditions = [
            'status' => 'OK',
            'category' => $request->category
        ];
        // $pmiPendingApproval = $this->resourceInterface->readCustomEloquent(Man::class,[],[],[
        //     'status' => 'PMIAPP',
        //     'ecrs_id' => $request->ecrs_id
        // ]);
        $ecr = $this->resourceInterface->readCustomEloquent(Ecr::class,$data,$relations,$conditions);
        if (!empty($statusArray)){
            $statusArray1 = $statusArray[0];
            if($statusArray1 != 'OK' && $statusArray1 != 'DIS' && $statusArray1 != 'CAN' ){
                $statusArray = ['FORAPP','PB','RUP',];
            }
            $ecr->whereHas('man_detail',function($query) use ($statusArray){
                // if is adminAccess exist deactivate the session condition
                $query->whereIn('status', $statusArray);
            });
        }
        if( blank($adminAccess) && blank($statusArray) ){
            $ecr->whereHas('man_detail.man_approvals_pending',function($query){
                 // if is adminAccess exist deactivate the session condition
                 $query->where('rapidx_user_id',session('rapidx_user_id'));
             });
        }

        if( $adminAccess === 'created'){
            $ecr->where('created_by' , session('rapidx_user_id'));
        }
        if( $adminAccess === 'all') {
            $ecr;
        }
        //If the Man Approval is OK / Zero, PMI Approvals Pending displayed
        // if ( $adminAccess === 'pmi' || $ecr->count() === 0) {
        // Show PMI-pending ECRs only when the PMI filter is selected.
        // Keeping the default/normal MAN view separate prevents it from being overwritten.
        if ( blank($adminAccess) || $adminAccess === 'pmi') {
            $data = [];
            $relations = [
                'pmi_approvals_pending.rapidx_user',
                'man_detail.man_approvals_pending.rapidx_user',
                'ecr_detail.dropdown_master_detail_description_of_change',
                'ecr_detail.dropdown_master_detail_reason_of_change',
            ];
            $conditions = [
                'status' => 'OK',
                'category' => $request->category,
            ];

            $ecr = $this->resourceInterface->readCustomEloquent(Ecr::class, $data, $relations, $conditions);

            $ecr->whereHas('man_detail', function ($query) {
                $query->where('status', 'PMIAPP')
                    ->whereNull('deleted_at');
            });

            $ecr->whereHas('pmi_approvals_pending', function ($query) {
                $query->where('status', 'PEN')
                    ->where('rapidx_user_id', session('rapidx_user_id'))
                    ->whereNull('deleted_at');
            });
        }
        $ecr->whereNull('deleted_at');
        return DataTables($ecr)
        ->addColumn('get_actions',function ($row) use ($request){
            $pmiApprovalsPending = $row->pmi_approvals_pending[0]->rapidx_user->id ?? "";
            $currentApprover = $row->man_detail->man_approvals_pending[0]['rapidx_user']['id'] ?? '';

            $manDetailStatus = $row->man_detail->status ?? '';
            $result = "";
            $result .= '<center>';
            $result .= '<div class="btn-group dropstart mt-4">';
            $result .= '<button type="button" class="btn btn-secondary dropdown-toggle btn-sm" data-bs-toggle="dropdown" aria-expanded="false">';
            $result .= '    Action';
            $result .= '</button>';
            $result .= '<ul class="dropdown-menu">';
            if($manDetailStatus === 'EXDISPO' || $manDetailStatus === 'EXDISAPP' || $manDetailStatus === 'OK'){
                //Upload External Disposition
                $result .= '<li><button class="dropdown-item" type="button" ecrs-id="'.$row->id.'" id="btnSaveDisposition"><i class="fa-solid fa-edit"></i> &nbsp;Add/Edit Disposition</button></li>';
                $result .= '   <li><button class="dropdown-item" type="button" man-status= "'.$manDetailStatus.'" ecrs-id="'.$row->id.'" id="btnGetEcrId"><i class="fa-solid fa-edit"></i> &nbsp;Edit</button></li>';
                $result .= '<li><button class="dropdown-item" type="button" man-status= "'.$manDetailStatus.'" ecrs-id="'.$row->id.'" man-details-id="'.$row->man_detail->id.'"id="btnViewManById"><i class="fa-solid fa-eye"></i> &nbsp;View/Approval</button></li>';
                return $result;
            }
            if($pmiApprovalsPending === session('rapidx_user_id') || $currentApprover ===  session('rapidx_user_id') || session('rapidx_department_id') === 22 || session('rapidx_department_id') === 1 || $row->created_by === session('rapidx_user_id') ){
                $result .= '   <li><button class="dropdown-item" type="button" man-status= "'.$manDetailStatus.'" ecrs-id="'.$row->id.'" man-details-id="'.$row->man_detail->id.'"id="btnViewManById"><i class="fa-solid fa-eye"></i> &nbsp;View/Approval</button></li>';
                $result .= '   <li><button class="dropdown-item" type="button" material-status= "'.$manDetailStatus.'" ecrs-id="'.$row->id.'" id="btnUploadRef"><i class="fa-solid fa-upload"></i> &nbsp;Upload Reference</button></li>';
            }
            if($manDetailStatus === "RUP" || $manDetailStatus === "DIS"){
                if($row->created_by === session('rapidx_user_id')){
                    $result .= '   <li><button class="dropdown-item" type="button" man-status= "'.$manDetailStatus.'" ecrs-id="'.$row->id.'" id="btnGetEcrId"><i class="fa-solid fa-edit"></i> &nbsp;Edit</button></li>';
                    $result .= '   <li><button class="dropdown-item" type="button" material-status= "'.$manDetailStatus.'" ecrs-id="'.$row->id.'" id="btnUploadRef"><i class="fa-solid fa-upload"></i> &nbsp;Upload Reference</button></li>';
                }

            }


            $result .= '</ul>';
            $result .= '</div>';
            $result .= '</center>';
            return $result;
        })
        ->addColumn('get_status',function ($row) use($request){
            $manDetailStatus = $row->man_detail->status ?? '';
            $currentApprover = $row->man_detail->man_approvals_pending[0]['rapidx_user']['name'] ?? '';
            $getStatus = $this->commonInterface->getStatus4m($manDetailStatus);
            $result = '';
            $result .= '<center>';
            $result .= '<span class="'.$getStatus['bgStatus'].'"> '.$getStatus['status'].' </span>';
            $result .= '<br>';
            if( $currentApprover != ''){
                $result .= '<span class="badge rounded-pill bg-danger"> '.$currentApprover.' </span>';
            }
            if( $manDetailStatus === 'PMIAPP' ){ //TODO: Last Status PMI Internal

                $currentApprover = $row->pmi_approvals_pending[0]['rapidx_user']['name'] ?? '';
                $approvalStatus = $row->man_detail->approval_status;
                $getPmiApprovalStatus = $this->commonInterface->getPmiApprovalStatus($approvalStatus);
                $result .= '<span class="badge rounded-pill bg-danger"> '.$getPmiApprovalStatus['approvalStatus'].' '.$currentApprover.' </span>';
            }
            $result .= '</center>';
            $result .= '</br>';
            return $result;
        })
        ->addColumn('get_details',function ($row) use($request) {

            $date = Carbon::parse($row->man_detail->created_at); //String to Object Date conversion

            // Number of working days to add
            $daysToAdd = 14;

            while ($daysToAdd > 0) {
                $date->addDay(); // add one day at a time
                if ($date->isWeekday()) { // exclude Saturday & Sunday
                    $daysToAdd--;
                }
            }

            $result = '';
            $result .= '<p class="card-text"><strong>'. $row->internal_external.'</strong></p>';
            $result .= '<p class="card-text"><strong>Customer Name:</strong> ' . $row->customer_name . '</p>';
            $result .= '<p class="card-text"><strong>Part Number:</strong> ' . $row->part_no . '</p>';
            $result .= '<p class="card-text"><strong>Part Name:</strong> ' . $row->part_name . '</p>';
            $result .= '<p class="card-text"><strong>Device Code:</strong> ' . $row->device_name . '</p>';
            $result .= '<p class="card-text"><strong>Product Line:</strong> ' . $row->product_line . '</p>';
            $result .= '<p class="card-text"><strong>Date of Request:</strong> ' . $row->date_of_request . '</p>';
            $result .= '<p class="card-text"><strong>Target Completion:</strong> ' .$date->toDateString(). '</p>';
            return $result;
        })
        ->addColumn('get_attachment',function ($row) use ($request){
            $result = '';
            $result .= '<center>';
            $result .= "<a class='btn btn-outline-danger btn-sm mr-1 mt-3' ecrs-id='".$row->id."' encrypted-ecr-id='".encrypt($row->id)."' man-status='".$row->man_detail->status."'
            internal-external='".$row->internal_external."' id='btnViewManRef'>Attachment</a>";
            $result .= '</center>';
            return $result;
        })
        ->addColumn('created_by', function ($row) {
            // Keeping your code exactly as you asked
            $rapidx = RapidxUser::where('id', $row->created_by)->first();
            return '<center><p>' . ($rapidx->name ?? '') . '</p></center>';
        })
        ->addColumn('change_details', function ($row) {
            if (!empty($row->ecr_detail) && count((array)$row->ecr_detail) > 0) {
                $reasonOfChange = $row->ecr_detail->dropdown_master_detail_reason_of_change->dropdown_masters_details ?? 'N/A';
                $descriptionOfChange = $row->ecr_detail->dropdown_master_detail_description_of_change->dropdown_masters_details ?? 'N/A';
            } else {
                $reasonOfChange = 'N/A';
                $descriptionOfChange = 'N/A';
            }
            $result = '';
            $result .= '<p class="card-text"><strong>Reason of Change:</strong> ' . $reasonOfChange . '</p>';
            $result .= '<p class="card-text"><strong>Description of Change:</strong> ' . $descriptionOfChange . '</p>';
            return $result;
        })
        ->filterColumn('created_by', function($query, $keyword) {
            // 1. Go to the RapidX database and find all User IDs that match the name
            $userIds = RapidxUser::where('name', 'like', "%{$keyword}%")
                ->pluck('id') // Get just the IDs (e.g., [1, 5, 12])
                ->toArray();

            // 2. Tell the main query to only show rows where 'created_by' is in that list
            $query->whereIn('created_by', $userIds);
        })
        ->rawColumns([
            'created_by',
            'get_actions',
            'get_status',
            'get_details',
            'get_attachment',
            'change_details',
        ])
        ->make(true);
    }
    public function loadManByEcrId(Request $request){
        try {
            $data = [];
            $relations = [
                'rapidx_user_qc_inspector_operator',
                'rapidx_user_trainer',
                'rapidx_user_lqc_supervisor',
                'man_pending_approvals',
                'man',
                'ecr',
            ];
            $conditions = [
                'ecrs_id' => $request->ecrsId ?? ''
            ];
            $ecrDetail = $this->resourceInterface->readWithRelationsConditionsActive(ManDetail::class,$data,$relations,$conditions);
            return DataTables($ecrDetail)
            ->addColumn('get_actions',function ($row){
                $currentAppprover = $row->man_pending_approvals->rapidx_user_id ?? "";
                $status = $row->man_pending_approvals->status ?? "";
                $approvalStatus = $row->man_pending_approvals->approval_status ?? "";
                $result = '';
                if($currentAppprover === session('rapidx_user_id')){
                    if(($status != 'PMIAPP' && $approvalStatus != 'CHCK')){
                        $result .= "<button class='btn btn-outline-info btn-sm mr-1 mb-3' ecrs-id = '".$row->ecrs_id."' man-details-id='".$row->id."' id='btnManDetailsId'> <i class='fa-solid fa-pen-to-square'></i></button>";
                    }

                }
                if($approvalStatus === 'CHCK' && $currentAppprover === session('rapidx_user_id')){
                    $result .= "<button class='btn btn-outline-success btn-sm mr-1' ecrs-id = '".$row->ecrs_id."' man-details-id='".$row->id."' id='btnManChecklistId'> <i class='fa-solid fa-check'></i></button>";
                    $result .= '</center>';
                }
                if($row->man->status === 'DIS' && $row->ecr->created_by === session('rapidx_user_id')){
                    $result .= "<button class='btn btn-outline-info btn-sm mr-1 mb-3' ecrs-id = '".$row->ecrs_id."' man-details-id='".$row->id."' id='btnManDetailsId'> <i class='fa-solid fa-pen-to-square'></i></button>";
                }
                return $result;
            })
            ->addColumn('qc_inspector_operator',function ($row){
                $result = '';
                $result .= $row->qc_inspector_operator ?? 'N/A';
                return $result;
            })
            ->addColumn('trainer',function ($row){
                $result = '';
                $result .= $row->rapidx_user_trainer->name ?? null;
                return $result;
            })
            ->addColumn('lqc_supervisor',function ($row){
                $result = '';
                $result .= $row->rapidx_user_lqc_supervisor->name ?? null;
                return $result;
            })
            ->addColumn('trainer_result',function ($row){
                $result = '';
                switch ($row->trainer_result) {
                    case 'OK':
                        $bgColor = 'bg-success text-white';
                        break;
                    case 'NG':
                        $bgColor = 'bg-danger text-white';
                        break;
                    default:
                        $bgColor = 'bg-secondary text-white';
                        break;
                }
                $result .='<span class="badge '.$bgColor.'"> '.$row->trainer_result.' </span>';
                return $result;
            })
            ->addColumn('lqc_result',function ($row){
                $result = '';
                switch ($row->lqc_result) {
                    case 'PASSED':
                        $bgColor = 'bg-success text-white';
                        break;
                    case 'FAILED':
                        $bgColor = 'bg-danger text-white';
                        break;
                    default:
                        $bgColor = 'bg-secondary text-white';
                        break;
                }
                $result .='<span class="badge '.$bgColor.'"> '.$row->lqc_result.' </span>';
                return $result;
            })
            ->rawColumns([
                'get_actions',
                'qc_inspector_operator',
                'trainer',
                'trainer_result',
                'lqc_supervisor',
                'lqc_result',
            ])
            ->make(true);
        } catch (Exception $e) {
            throw $e;

        }
    }
    public function loadManChecklist(Request $request){
        try {
            $data = [];
            $relations = [];
            $conditions = [
                'dropdown_masters_id' => $request->dropdown_masters_id
            ];
            $man_checklist_data = [];
            $man_checklist_relations = [];
            $man_checklist_conditions = [
                'man_id' => $request->manDetailsId,
            ];

            $dropdownMasterDetail = $this->resourceInterface->readCustomEloquent(DropdownMasterDetail::class,$data,$relations,$conditions);
            $dropdownMasterDetail->orderBy('dropdown_masters_details');
            // return $classificationRequirement; dropdown_masters_details
            $manChecklist = $this->resourceInterface->readWithRelationsConditionsActive(ManChecklist::class,$man_checklist_data,$man_checklist_relations,$man_checklist_conditions);
            return DataTables($dropdownMasterDetail)
            ->addColumn('get_actions',function ($row) use($manChecklist) {
                // return 'true';
                $manChecklistCollection = collect($manChecklist);
                $manChecklistMatch = $manChecklistCollection->firstWhere('dropdown_master_details_id', $row->id);
                $manChecklistId = $manChecklistMatch['id'] ?? '';
                $cSelected = $manChecklistMatch['decision'] === 'C' ? 'selected' : '';
                $xSelected = $manChecklistMatch['decision'] === 'X' ? 'selected' : '';
                if($manChecklistId === ''){
                    $isValid = "is-invalid";
                    $emptySelected = "selected";
                }else{
                    $isValid = "";
                    $emptySelected = "";
                }
                $result = '';
                $result .= '<center>';
                $result .= "<select id='btnChangeManChecklistDecision' class='form-select btn-change-ecr-req-decision ".$isValid."' ref=btnChangeManChecklistDecision man-checklists-id ='".$manChecklistId."' dropdown-master-details-id='".$row->id."'>";
                $result .=  "<option value='' ".$emptySelected." disabled> --Select-- </option>";
                $result .=  "<option value='C' ".$cSelected."> √ </option>";
                $result .=  "<option value='X' ".$xSelected."> X </option>";
                $result .=  "</select>";
                $result .= '</center>';
                return $result;
            })
            ->rawColumns([
                'get_actions',
            ])
            ->make(true);
        } catch (Exception $e) {
            throw $e;
        }
    }
    public function loadManApproverSummaryEcrsId (Request $request){
        try {
            $ecrsId = $request->ecrsId ?? "";
            $data = [];
            $relations = [
                'rapidx_user'
            ];
            $conditions = [
                'ecrs_id' => $ecrsId
            ];
            $methodpproval = $this->resourceInterface->readCustomEloquent(ManApproval::class,$data,$relations,$conditions);
            $methodpproval = $methodpproval
            ->whereNotNull('rapidx_user_id')
            ->orderBy('id','asc')
            ->get();
            return DataTables($methodpproval)
            ->addColumn('get_count',function ($row) use(&$ctr){
                $ctr++;
                $result = '';
                $result .= $ctr;
                $result .= '</br>';
                return $result;
            })
            ->addColumn('get_approver_name',function ($row){
                $result = '';
                $result .= $row->rapidx_user['name'];
                $result .= '</br>';
                return $result;
            })
            ->addColumn('get_role',function ($row){
                $getApprovalStatus = $this->getApprovalStatus($row->approval_status);
                $result = '';
                $result .= '<center>';
                $result .= '<span class="badge rounded-pill bg-primary"> '.$getApprovalStatus['approvalStatus'].'</span>';
                $result .= '<center>';
                $result .= '</br>';
                return $result;
            })
            ->addColumn('get_status',function ($row){
                switch ($row->status) {

                    case 'PEN':
                        $status = 'PENDING';
                        $bgColor = 'badge rounded-pill bg-warning';
                        break;
                    case 'APP':
                        $status = 'APPROVED';
                        $bgColor = 'badge rounded-pill bg-success';
                        break;
                    case 'DIS':
                        $status = 'DISAPPROVED';
                        $bgColor = 'badge rounded-pill bg-danger';
                        break;
                    default:
                        $status = '---';
                        $bgColor = '';
                        break;
                }

                $result = '';
                $result .= '<center>';
                $result .= '<span class="'.$bgColor.'"> '.$status.' </span>';
                $result .= '<br>';
                $result .= '</br>';
                return $result;
            })
            ->rawColumns(['get_count','get_status','get_approver_name','get_role'])
            ->make(true);
        } catch (Exception $e) {
            throw $e;
        }
    }
    public function getManById(Request $request){
        try {
            $data = [];
            $relations = [
            ];
            $conditions = [
                'id' => $request->manId
            ];
            $man = $this->resourceInterface->readWithRelationsConditionsActive(ManDetail::class,$data,$relations,$conditions);
            return response()->json(['is_success' => 'true','man'=>$man[0]]);
        } catch (Exception $e) {
            throw $e;
        }
    }
    public function manChecklistDecisionChange(Request $request){
        try {
            if( isset($request->manChecklistsId) ){ //edit
                // return 'edit';
                $conditions = [
                    'id' => $request->manChecklistsId
                ];
                $data = [
                    // 'dropdown_master_details_id' => $request->dropdownMasterDetailsId,
                    'decision' => $request->manChecklistValue,
                ];

                $this->resourceInterface->updateConditions(ManChecklist::class,$conditions,$data);
            }else{ //add
                $data = [
                    'dropdown_master_details_id' => $request->dropdownMasterDetailsId,
                    'decision' => $request->manChecklistValue,
                    'man_id' => $request->manDetailsId,
                ];
                $this->resourceInterface->create(ManChecklist::class,$data);
            }

            return response()->json(['is_success' => 'true']);
        } catch (Exception $e) {

            throw $e;
        }
    }
    public function isManRequirementsComplete($ecrsId){ //Requirement
        //ECR Details, Man Details
        $isEcrDetailsActiveCount = EcrDetail::where('ecrs_id',$ecrsId)
        ->whereNull('deleted_at')
        ->count();
        $ecrDetails = EcrDetail::where('ecrs_id',$ecrsId)
        ->whereNull('deleted_at');
        // ->get();
        $arrColumnEcrDetails = [
            'type_of_part',
            'change_imp_date',
            // 'doc_sub_date',
            'doc_to_be_sub',
            'customer_approval',
        ];
        collect($arrColumnEcrDetails)->each(function ($arrColumnEcrDetailsRows) use ($ecrDetails) {
        //    return  $ecrDetails;
            $ecrDetails->whereNotNull($arrColumnEcrDetailsRows)->count();
        });

        $ecrDetailsNotNullCount = $ecrDetails->count();
        //Ecr Details Should be Completed
        if($ecrDetailsNotNullCount != $isEcrDetailsActiveCount){
            return [
                'isSuccess' => 'false',
                'msg' => 'Please complete the ECR Details Above'
            ];
        }
        //Man Details Should be Saved
        $man = ManDetail::where('ecrs_id',$ecrsId)
        ->whereNull('deleted_at')
        ->count();
        if($man === 0){
            return [
                'isSuccess' => 'false',
                'msg' => 'Please complete the Man Details Above'
            ];
        }
        //Man Details Should be saved
        $manApproval = ManApproval::where('ecrs_id',$ecrsId)
        ->whereNull('deleted_at')
        ->count();
        if($manApproval === 0){
            return [
                'isSuccess' => 'false',
                'msg' => 'Please save the Man Approvers'
            ];
        }

        return [
            'isSuccess' => 'true',
            'msg' => 'Ecr Details & Man Details Completed'
        ];
    }
    public function isTrainerManRequirementsComplete($ecrsId){ //Requirement
        //Man Details Should be Saved
        $isManDetailActiveCount = ManDetail::where('ecrs_id',$ecrsId)
        ->whereNull('deleted_at')
        ->count();
        $manDetail = ManDetail::where('ecrs_id',$ecrsId)
        ->whereNull('deleted_at');
        // ->get();
        $arrColumnManDetail = [
            'trainer_sample_size',
            'trainer_result',
        ];
        collect($arrColumnManDetail)->each(function ($arrColumnManDetailRows) use ($manDetail) {
        //    return  $ManDetail;
            $manDetail->whereNotNull($arrColumnManDetailRows)->count();
        });

        $ManDetailNotNullCount = $manDetail->count();
        //Ecr Details Should be Completed
        if($ManDetailNotNullCount != $isManDetailActiveCount){
            return [
                'isSuccess' => 'false',
                'msg' => 'Please Trainer Result and Sample Size'
            ];
        }
        return [
            'isSuccess' => 'true',
            'msg' => 'LQC Requirement Completed !'
        ];
    }
    public function isLqcManRequirementsComplete($ecrsId){ //Requirement
        //Man Details Should be Saved
        $isManDetailActiveCount = ManDetail::where('ecrs_id',$ecrsId)
        ->whereNull('deleted_at')
        ->count();
        $manDetail = ManDetail::where('ecrs_id',$ecrsId)
        ->whereNull('deleted_at');
        // ->get();
        $arrColumnManDetail = [
            'lqc_sample_size',
            'lqc_result',
        ];
        collect($arrColumnManDetail)->each(function ($arrColumnManDetailRows) use ($manDetail) {
        //    return  $ManDetail;
            $manDetail->whereNotNull($arrColumnManDetailRows)->count();
        });

        $ManDetailNotNullCount = $manDetail->count();
        //Ecr Details Should be Completed
        if($ManDetailNotNullCount != $isManDetailActiveCount){
            return [
                'isSuccess' => 'false',
                'msg' => 'Please LQC Result and Sample Size'
            ];
        }
        return [
            'isSuccess' => 'true',
            'msg' => 'LQC Requirement Completed !'
        ];
    }
    public function isChecklistManRequirementsComplete($ecrsId){ //Requirement
        //Man Details Should be Saved
        $man = ManDetail::where('ecrs_id',$ecrsId)
        ->whereNull('deleted_at')
        ->get(['id']);
        //Read if the All Man Details have Man Checklist
        $arrMan = collect($man)->map(function($arrMan){
           return $isManChecklistActiveCount = ManChecklist::where('man_id',$arrMan->id)
           ->whereNull('deleted_at')
           ->count();
        })->toArray();
        //Count All Empty Checklist / Zero = Empty Checklist
        $isManChecklistComplete = collect($arrMan)->filter(function($value) {
            return $value === 0;
        })->count();

        if($isManChecklistComplete > 0){
            return [
                'isSuccess' => 'false',
                'msg' => 'Please Complete the Man Checklist !'
            ];
        }
        return [
            'isSuccess' => 'true',
            'msg' => ' Man Checklist Requirement is Completed !'
        ];
    }
    //Common Function
    public function getStatus($status){

        try {
             switch ($status) {
                 case 'RUP':
                     $status = 'For Requestor Update';
                     $bgStatus = 'badge rounded-pill bg-primary';
                     break;
                case 'FORAPP':
                    $status = 'For Approval';
                    $bgStatus = 'badge rounded-pill bg-warning';
                    break;
                case 'PMIAPP':
                    $status = 'PMI Approval';
                    $bgStatus = 'badge rounded-pill bg-info';
                    break;
                case 'OK':
                    $status = 'Completed';
                    $bgStatus = 'badge rounded-pill bg-success';
                    break;
                 case 'DIS':
                     $status = 'DISAPPROVED';
                     $bgStatus = 'badge rounded-pill bg-danger';
                     break;
                 default:
                     $status = '';
                     $bgStatus = '';
                     break;
             }
             return [
                 'status' => $status,
                 'bgStatus' => $bgStatus,
             ];
        } catch (Exception $e) {
            throw $e;
        }
    }
    public function getApprovalStatus($approval_status){
        try {
             switch ($approval_status) {
                case 'RUP':
                    $approvalStatus = 'For Requestor Update:';
                    break;
                case 'TRNR':
                    $approvalStatus = 'Trainer:';
                    break;
                case 'LQCSUP':
                    $approvalStatus = 'LQC Supervisor:';
                    break;
                case 'CHCK':
                    $approvalStatus = 'For Checklist Update:';
                    break;
                case 'QCSECHEAD':
                    $approvalStatus = 'LQC Section Head:';
                    break;
                 default:
                     $approvalStatus = '';
                     break;
             }
             return [
                 'approvalStatus' => $approvalStatus,
             ];

        } catch (Exception $e) {
            throw $e;
        }
    }

}

