<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Requests\MethodApprovalRequest;
use App\Http\Requests\MethodFileRequest;
use App\Interfaces\CommonInterface;
use App\Interfaces\EmailInterface;
use App\Interfaces\ResourceInterface;
use App\Models\BeforeAfterFileStorage;
use App\Models\Ecr;
use App\Models\ExternalDisposition;
use App\Models\MachineApproval;
use App\Models\Method;
use App\Models\MethodApproval;
use App\Models\RapidxUser;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MethodController extends Controller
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
    public function saveMethod(Request $request, MethodFileRequest $methodFileRequest,MethodApprovalRequest $machineApprovalRequest){ // Transfer File from Method ID into ECR Id -nchange
        // Create Table, Insert Storage Id to Method, Machine,etc. , Save in Storage , Save Id Storage
        try {
            DB::beginTransaction();
            $fileRequestValidated = [];
            $methodRequestValidated = [];
            $ecrsId = $methodFileRequest->ecrsId;
            $methodsId = $methodFileRequest->methodsId;

            if($methodFileRequest->hasfile('methodRefBefore') && $methodFileRequest->hasfile('methodRefAfter')){
                $arrUploadFile = $this->commonInterface->uploadFileImg($methodFileRequest->methodRefBefore,$methodFileRequest->methodRefAfter,$ecrsId,'method'); //nchange
                $impOriginalFilenameBefore = implode(' | ',$arrUploadFile['arr_original_filename_before']);
                $impFilteredDocumentNameBefore = implode(' | ',$arrUploadFile['arr_filtered_document_name_before']);
                $impOriginalFilenameAfter = implode(' | ',$arrUploadFile['arr_original_filename_after']);
                $impFilteredDocumentNameAfter = implode(' | ',$arrUploadFile['arr_filtered_document_name_after']);

                // $beforeAfterFileStorageId =$this->resourceInterface->create(BeforeAfterFileStorage::class,$fileRequestValidated);

                $fileRequestValidated = [
                    'ecrs_id' => $ecrsId,
                    'original_filename_before' => $impOriginalFilenameBefore,
                    'filtered_document_name_before' => $impFilteredDocumentNameBefore,
                    'original_filename_after' => $impOriginalFilenameAfter,
                    'filtered_document_name_after' => $impFilteredDocumentNameAfter,
                    'file_path' => 'method',
                ];
                $this->commonInterface->saveBeforeAfterFileStorage($fileRequestValidated);
            }
            $conditions = [
                'id' =>  $methodsId
            ];


            $this->resourceInterface->updateConditions(Method::class,$conditions,$methodRequestValidated);
            $arrMachineApprovalRequest = [
                'PRDNAB'  => $request->prdnAssessedBy,
                'PRDNCB'  => $request->prdnCheckedBy,
                'PPCAB'   => $request->ppcAssessedBy,
                'PPCCB'   => $request->ppcCheckedBy,
                'MENGAB'  => $request->proEnggAssessedBy,
                'MENGCB'  => $request->proEnggCheckedBy,
                'PENGAB'  => $request->mainEnggAssessedBy,
                'PENGCB'  => $request->mainEnggCheckedBy,
                'LQCAB'   => $request->qcAssessedBy,
                'LQCCB'   => $request->qcCheckedBy,
            ];

           $methodApprovalValidated = collect($arrMachineApprovalRequest)->flatMap(function ($users,$approvalStatus) use ($request,$ecrsId){
                return collect($users)->map(function ($userId) use ($request,$approvalStatus,&$ecrsId){
                    return [
                        'ecrs_id' => $ecrsId,
                        'methods_id' => $request->methodsId,
                        'rapidx_user_id' => $userId == 0 ? NULL : $userId,
                        'approval_status' => $approvalStatus,
                        'created_at' => now(),
                    ];
                });

            })->toArray();
            MethodApproval::where('methods_id',$methodsId)->delete();
            MethodApproval::insert($methodApprovalValidated);
            $methodApproval =  MethodApproval::whereNotNull('rapidx_user_id')
            ->whereNull('deleted_at')
            ->where('methods_id', $methodsId)
            ->first();
            if ($methodApproval) {
                $methodApproval->update(['status' => 'PEN']);
                Method::where('id', $methodsId)->first()
                ->update([
                    'approval_status' => $methodApproval->approval_status,
                    'status' => 'FORAPP', //FOR APPROVAL
                ]);
            }
            //Reset the PMI Approval
            /*
                PmiApproval::whereNotNull('rapidx_user_id')
                ->where('ecrs_id', $currentEcrsId)
                ->update([
                    'status' => '-',
                    'remarks' => '',
                ]);
                //Update Pending PMI Approval
                $firstPmiApproval =  PmiApproval::whereNotNull('rapidx_user_id')
                ->where('ecrs_id', $currentEcrsId)
                ->first();
                if ($firstPmiApproval) {
                    $firstPmiApproval->update(['status' => 'PEN']);
                }
            */
           $ecrApprovalCurrent = MethodApproval::where('ecrs_id',$ecrsId)
            ->whereNotNull('rapidx_user_id')
            ->where('status','PEN')
            ->first();
            $ecrCurrentApproval = $this->emailInterface->getEmailByRapidxUserId( $ecrApprovalCurrent->rapidx_user_id);
            $to = $ecrCurrentApproval['email'] ?? '';
            $from = 'issinfoservice@pricon.ph';
            $subject = "FOR APPROVAL: Method (4M)";
            $from_name = "4M Change Control Management System";
            $msg = $this->emailInterface->ecrEmailMsgByCategory($ecrsId,'METHOD');
            $emailData = [
                "to" =>$to,
                "cc" =>"",
                "bcc" =>"mclegaspi@pricon.ph,rdahorro@pricon.ph,jggabuat@pricon.ph",
                "from" => $from,
                "from_name" =>$from_name ?? "4M Change Control Management System",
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
            return response()->json(['is_success' => 'true']);
        } catch (Exception $e) {
            DB::rollback();
            throw $e;
        }
    }

    public function saveMethodApprovalTest1(Request $request){
        try {
            date_default_timezone_set('Asia/Manila');
            DB::beginTransaction();
            $selectedId = $request->selectedId;
            //Get Current Ecr Approval is equal to Current Session
            $methodApprovalCurrent = MethodApproval::where('methods_id',$selectedId)
            ->whereNotNull('rapidx_user_id')
            ->where('status','PEN')
            ->first();
            if($methodApprovalCurrent->rapidx_user_id != session('rapidx_user_id')){
                return response()->json(['isSuccess' => 'false','msg' => 'You are not the current approver !'],500);
            }
            //Update the machine Approval Status
            $methodApprovalCurrent->update([
                'status' => $request->status,
                'remarks' => $request->remarks,
            ]);
            //Get the ECR Approval Status & Id, Update the Approval Status as PENDING
           $methodApproval = MethodApproval::where('methods_id',$selectedId)
           ->whereNotNull('rapidx_user_id')
           ->where('status','-')
           ->limit(1)
           ->get(['id','approval_status']);
            if ( count($methodApproval) != 0){
                $methodApprovalValidated = [
                    'status' => 'PEN',
                ];
                $methodApprovalConditions = [
                    'id' => $methodApproval[0]->id,
                ];
                $this->resourceInterface->updateConditions(MethodApproval::class,$methodApprovalConditions,$methodApprovalValidated);
                //Update the ECR Approval Status
                $enviromentConditions = [
                    'id' => $selectedId,
                ];
                $enviromentValidated = [
                    'approval_status' => $methodApproval[0]->approval_status,
                ];
                $this->resourceInterface->updateConditions(Method::class,$enviromentConditions,$enviromentValidated);
            }else{
                $enviromentConditions = [
                    'id' => $selectedId,
                ];
                $enviromentValidated = [
                    'status' => 'PMIAPP',
                    'approval_status' => 'EXQC',
                ];
                $this->resourceInterface->updateConditions(Method::class,$enviromentConditions,$enviromentValidated);
            }
             //DISAPPROVED ECR
             if($request->status === "DIS"){
                $conditions = [
                    'id' => $selectedId,
                ];
                $requestValidated = [
                    'status' => 'DIS',
                    'approval_status' => 'DIS', //Repeat the status
                ];
                $this->resourceInterface->updateConditions(Method::class,$conditions,$requestValidated);
            }
            DB::commit();
            return response()->json(['is_success' => 'true']);
        } catch (Exception $e) {
            DB::rollback();
            throw $e;
        }
    }
    public function saveMethodApproval(Request $request){
        try {
            date_default_timezone_set('Asia/Manila');
            DB::beginTransaction();
            $selectedId = $request->selectedId;
            //Get Current Ecr Approval is equal to Current Session
            $methodApprovalCurrent = MethodApproval::where('methods_id',$selectedId)
            ->whereNotNull('rapidx_user_id')
            ->where('status','PEN')
            ->first();
            $methodCurrent = Method::findOrFail($selectedId);
            //Get Current Status
            $ecrDetails= Ecr::where('id',$methodCurrent->ecrs_id)->get(['id','approval_status','status','category','ecr_no','created_by']);
            $createdByEmail= $this->emailInterface->getEmailByRapidxUserId($ecrDetails[0]->created_by ?? '');

            if($methodApprovalCurrent->rapidx_user_id != session('rapidx_user_id')){
                return response()->json(['isSuccess' => 'false','msg' => 'You are not the current approver !'],500);
            }

            //Update the machine Approval Status
            $methodApprovalCurrent->update([
                'status' => $request->status,
                'remarks' => $request->remarks,
            ]);
            //Get the ECR Approval Status & Id, Update the Approval Status as PENDING
            $methodApproval = MethodApproval::where('methods_id',$selectedId)
           ->whereNotNull('rapidx_user_id')
           ->where('status','-')
           ->limit(1)
           ->get(['id','approval_status','rapidx_user_id']);
            //DISAPPROVED ECR
            if($request->status === "DIS"){
                $conditions = [
                    'id' => $selectedId,
                ];
                $requestValidated = [
                    'status' => 'DIS',
                    'approval_status' => 'DIS', //Repeat the status
                ];
                $this->resourceInterface->updateConditions(Method::class,$conditions,$requestValidated);
                //Send DISAPPROVED Email to Requestor
                $to = $requestedBy['email'] ?? '';
                $currentSession = $this->emailInterface->getEmailByRapidxUserId( session('rapidx_user_id'));
                $from = $currentSession;
                $from_name = "4M Change Control Management System";
                $subject = "DISAPPROVED: METHOD (4M CMS)";
                $header = "Your METHOD 4M has been DISAPPROVED";
                $msg = $this->emailInterface->ecrEmailMsgByCategoryHeader($methodCurrent->ecrs_id,$header);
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
            if ( count($methodApproval) != 0){
                $currentApproval = $this->emailInterface->getEmailByRapidxUserId($methodApproval[0]->rapidx_user_id);
                $methodApprovalValidated = [
                    'status' => 'PEN',
                ];
                $methodApprovalConditions = [
                    'id' => $methodApproval[0]->id,
                ];
                $this->resourceInterface->updateConditions(MethodApproval::class,$methodApprovalConditions,$methodApprovalValidated);
                //Update the ECR Approval Status
                $enviromentConditions = [
                    'id' => $selectedId,
                ];
                $enviromentValidated = [
                    'approval_status' => $methodApproval[0]->approval_status,
                ];
                $this->resourceInterface->updateConditions(Method::class,$enviromentConditions,$enviromentValidated);

                //Send Approval Email
                $msg = $this->emailInterface->ecrEmailMsgByCategory($methodCurrent->ecrs_id,'METHOD');
                //Send For Approval Email to Next Approver
                $to = $currentApproval['email'] ?? '';
                $from = $createdByEmail['email'] ?? '';
                $subject = "FOR YOUR APPROVAL:  Method (4M)";
                $from_name = "4M Change Control Management System";
            }else{
                $enviromentConditions = [
                    'id' => $selectedId,
                ];
                $enviromentValidated = [
                    'status' => 'PMIAPP',
                    'approval_status' => 'PB',
                ];
                $this->resourceInterface->updateConditions(Method::class,$enviromentConditions,$enviromentValidated);
                //Send APPROVED Email to Requestor
                $to = $requestedBy['email'] ?? '';
                $currentSession = $this->emailInterface->getEmailByRapidxUserId( session('rapidx_user_id'));
                $from = 'issinfoservice@pricon.ph';
                $from_name = "4M Change Control Management System";
                $subject = "PENDING PMI APPROVAL: MATERIAL (4M CMS)";
                $header = "Please Monitor your METHOD 4M";
                $msg = $this->emailInterface->ecrEmailMsgByCategoryHeader($methodCurrent->ecrs_id,$header);

            }

            $emailData = [
                "to" => $to,
                "cc" => $from,
                "bcc" =>"mclegaspi@pricon.ph,rdahorro@pricon.ph,jggabuat@pricon.ph",
                // "bcc" =>"mrronquez@pricon.ph",
                "from" => $from,
                "from_name" => $from_name ?? "4M Change Control Management System",
                "subject" => $subject,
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
            return response()->json(['is_success' => 'true']);
        } catch (Exception $e) {
            DB::rollback();
            throw $e;
        }
    }
    public function loadMachineApproverSummaryMaterialId (Request $request){
        try {
            $methodsId = $request->methodsId ?? "";
            $data = [];
            $relations = [
                'rapidx_user'
            ];
            $conditions = [
                'methods_id' => $methodsId
            ];
            $methodApproval = $this->resourceInterface->readCustomEloquent(MethodApproval::class,$data,$relations,$conditions);
            $methodApproval = $methodApproval
            ->whereNotNull('rapidx_user_id')
            ->whereNull('deleted_at')
            ->orderBy('id','asc')
            ->get();
            return DataTables($methodApproval)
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
    public function loadMethodEcrByStatus(Request $request){
        try {
            // return 'true';
            $adminAccess = $request->adminAccess;
            $data = [];
            $statusArray = [];
            if ($request->filled('status')) {
                if (is_array($request->status)) {
                    $statusArray = $request->status;
                } else {
                    $statusArray = array_filter(explode(',', $request->status));
                }
            }
            $relations = [
                'method.method_approvals_pending',
                'method',
                'ecr_detail.dropdown_master_detail_description_of_change',
                'ecr_detail.dropdown_master_detail_reason_of_change',

            ];
            $conditions = [
                'status' => 'OK',
                'category' => $request->category
            ];
            $ecr = $this->resourceInterface->readCustomEloquent(Ecr::class,$data,$relations,$conditions);
            if (!empty($statusArray)){
                $statusArray1 = $statusArray[0];

                if($statusArray1 != 'OK' && $statusArray1 != 'DIS' && $statusArray1 != 'CAN' ){
                    $statusArray = ['FORAPP','PB','RUP',];
                }
                $ecr->whereHas('method',function($query) use ($statusArray){
                    // if is adminAccess exist deactivate the session condition
                    $query->whereIn('status', $statusArray);
                });
            }

            if( blank($adminAccess) && blank($statusArray) ){
                $ecr->whereHas('method.method_approvals_pending',function($query){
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
            // Show PMI-pending ECRs only when the PMI filter is selected.
            // Keeping the default/normal MAN view separate prevents it from being overwritten.
            if ( $ecr->count() === 0 || $adminAccess === 'pmi') {
                $data = [];
                $relations = [
                    'pmi_approvals_pending.rapidx_user',
                    'method.method_approvals_pending.rapidx_user',
                    'ecr_detail.dropdown_master_detail_description_of_change',
                    'ecr_detail.dropdown_master_detail_reason_of_change',
                ];
                $conditions = [
                    'status' => 'OK',
                    'category' => $request->category,
                ];

                $ecr = $this->resourceInterface->readCustomEloquent(Ecr::class, $data, $relations, $conditions);

                $ecr->whereHas('material', function ($query) {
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
                // Dropdown menu links
                $methodStatus = $row->method->status ?? "";
                $currentApprover = $row->method->method_approvals_pending[0]['rapidx_user']['id'] ?? '';

                $pmiApprovalsPending = $row->pmi_approvals_pending[0]->rapidx_user->id ?? "";
                $result = "";
                $result .= '<center>';
                $result .= '<div class="btn-group dropstart mt-4">';
                $result .= '<button type="button" class="btn btn-secondary dropdown-toggle btn-sm" data-bs-toggle="dropdown" aria-expanded="false">';
                $result .= '    Action';
                $result .= '</button>';
                $result .= '<ul class="dropdown-menu">';
                if($methodStatus === 'EXDISPO' || $methodStatus === 'EXDISAPP' || $methodStatus === 'OK'){
                    //Upload External Disposition
                    $result .= '<li><button class="dropdown-item" type="button" ecrs-id="'.$row->id.'" id="btnSaveDisposition"><i class="fa-solid fa-edit"></i> &nbsp;Add/Edit Disposition</button></li>';
                    // $result .= '<li><button class="dropdown-item" type="button" methods-id="'.$row->method->id.'" ecrs-id="'.$row->id.'" method-status= "'.$methodStatus.'" id="btnViewMethodById"><i class="fa-solid fa-eye"></i> &nbsp;View/Approval</button></li>';
                    // return $result;
                }
                // if($methodStatus === 'EXDISPO' && session('rapidx_department_id') === 22){
                // if($methodStatus === 'EXDISPO'){
                //     $result .= '<li><button class="dropdown-item" type="button" ecrs-id="'.$row->id.'" method-status= "'.$methodStatus.'" id="btnSaveDisposition"><i class="fa-solid fa-edit"></i> &nbsp;Add/Edit Disposition</button></li>';
                //     return $result;
                // }
                if($methodStatus === "RUP" || $methodStatus === "DIS" && $row->created_by === session('rapidx_user_id')){
                    $result .= '   <li><button class="dropdown-item" type="button" methods-id="'.$row->method->id.'" ecrs-id="'.$row->id.'" method-status= "'.$methodStatus.'" id="btnGetEcrId"><i class="fa-solid fa-edit"></i> &nbsp;Edit</button></li>';
                }
                if($pmiApprovalsPending === session('rapidx_user_id') || $currentApprover ===  session('rapidx_user_id')  || session('rapidx_department_id') === 22 || session('rapidx_department_id') === 1 || $row->created_by === session('rapidx_user_id')  ){
                    $result .= '<li><button class="dropdown-item" type="button" methods-id="'.$row->method->id.'" ecrs-id="'.$row->id.'" method-status= "'.$methodStatus.'" id="btnViewMethodById"><i class="fa-solid fa-eye"></i> &nbsp;View/Approval</button></li>';
                }
                $result .= '</ul>';
                $result .= '</div>';

                $result .= '</center>';
                return $result;
            })
            ->addColumn('get_status',function ($row) use($request){
                $methodStatus = $row->method->status ?? "";
                $currentApprover = $row->method->method_approvals_pending[0]['rapidx_user']['name'] ?? '';
                $getStatus = $this->commonInterface->getStatus4m($methodStatus);
                $result = '';
                $result .= '<center>';
                $result .= '<span class="'.$getStatus['bgStatus'].'"> '.$getStatus['status'].' </span>';
                $result .= '<br>';
                $getApprovalStatus = $this->getApprovalStatus($row->method->approval_status);
                if($row->status != 'DIS' && $currentApprover != ''){
                    $result .= '<span class="badge rounded-pill bg-danger"> '.$getApprovalStatus['approvalStatus'].' '.$currentApprover.' </span>';
                }
                if( $methodStatus === 'PMIAPP' ){ //TODO: Last Status PMI Internal
                    $currentApprover = $row->pmi_approvals_pending[0]['rapidx_user']['name'] ?? '';
                    $approvalStatus = $row->method->approval_status;
                    $getPmiApprovalStatus = $this->commonInterface->getPmiApprovalStatus($approvalStatus);
                    $result .= '<span class="badge rounded-pill bg-danger"> '.$getPmiApprovalStatus['approvalStatus'].' '.$currentApprover.' </span>';
                }
                if($methodStatus == "RUP"){
                    $result .= $row->rapidx_user_created_by->name ?? '';
                }
                $result .= '</center>';
                $result .= '</br>';
                return $result;
            })
            ->addColumn('get_attachment',function ($row) use ($request){
                $methodStatus = $row->method->status ?? "";
                $result = '';
                $result .= '<center>';
                $result .= '<a class="btn btn-outline-danger btn-sm mr-1 mt-3" type="button" methods-id="'.$row->method->id.'" selected-ecrs-id-encrypted = "'.encrypt($row->id).'"  ecrs-id="'.$row->id.'" method-status= "'.$methodStatus.'"  internal-external="'.$row->internal_external.'"  id="btnViewMethodRef"><i class="fa-solid fa-download"></i>Attachment</a>';
                $result .= '</center>';
                return $result;
            })
            ->addColumn('get_details',function ($row) use($request){
                $date = Carbon::parse($row->method->created_at); //String to Object Date conversion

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
                $result .= '<p class="card-text"><strong>Created By:</strong> ' . $row->rapidx_user_created_by->name ?? '' . '</p>';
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
                'get_attachment',
                'get_details',
                'change_details',
            ])
            ->make(true);
        } catch (Exception $e) {
            throw $e;
        }
    }
    public function loadMethodApproverSummaryMaterialId (Request $request){
        try {
            $methodsId = $request->methodsId ?? "";
            $data = [];
            $relations = [
                'rapidx_user'
            ];
            $conditions = [
                'methods_id' => $methodsId
            ];
            $methodpproval = $this->resourceInterface->readCustomEloquent(MethodApproval::class,$data,$relations,$conditions);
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
                 case 'EXDISPO':
                     $status = 'Waiting for External Disposition';
                     $bgStatus = 'badge rounded-pill bg-warning';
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
                case 'PRDNAB':
                    $approvalStatus = 'Production Assessed by:';
                    break;
                case 'PRDNCB':
                    $approvalStatus = 'Production Checked by:';
                    break;
                case 'PPCAB':
                    $approvalStatus = 'PPC Assessed by:';
                    break;
                case 'PPCCB':
                    $approvalStatus = 'PPC Checked by:';
                    break;
                case 'LQCAB':
                    $approvalStatus = 'QC Assessed by';
                    break;
                case 'LQCCB':
                    $approvalStatus = 'QC Checked by';
                    break;

                case 'MENGAB':
                    $approvalStatus = 'Maintenance Engg Assessed by';
                    break;
                case 'MENGCB':
                    $approvalStatus = 'Maintenance Engg Checked by';
                    break;
                case 'PENGAB':
                    $approvalStatus = 'Process Engg Assessed by';
                    break;
                case 'PENGCB':
                    $approvalStatus = 'Process Engg Checked by';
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
