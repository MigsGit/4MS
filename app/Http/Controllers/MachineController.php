<?php

namespace App\Http\Controllers;

use App\Exports\InternalMachineExport;
use App\Http\Controllers\Controller;
use App\Http\Requests\MachineApprovalRequest;
use App\Http\Requests\MachineFileRequest;
use App\Interfaces\CommonInterface;
use App\Interfaces\EmailInterface;
use App\Interfaces\ResourceInterface;
use App\Models\BeforeAfterFileStorage;
use App\Models\Ecr;
use App\Models\ExternalDisposition;
use App\Models\Machine;
use App\Models\MachineApproval;
use App\Models\RapidxUser;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Facades\Excel;

class MachineController extends Controller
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
    public function saveMachine(Request $request, MachineFileRequest $machineFileRequest,MachineApprovalRequest $machineApprovalRequest){
        try {
            DB::beginTransaction();
            $fileRequestValidated = [];
            $machineRequestValidated = [];
            $ecrsId = $machineFileRequest->ecrsId;
            $machinesId = $machineFileRequest->machinesId;
            if($machineFileRequest->hasfile('machineRefBefore') && $machineFileRequest->hasfile('machineRefAfter')){
               $arrUploadFile = $this->commonInterface->uploadFileImg($machineFileRequest->machineRefBefore,$machineFileRequest->machineRefAfter,$ecrsId,'machine');
                $impOriginalFilenameBefore = implode(' | ',$arrUploadFile['arr_original_filename_before']);
                $impFilteredDocumentNameBefore = implode(' | ',$arrUploadFile['arr_filtered_document_name_before']);
                $impOriginalFilenameAfter = implode(' | ',$arrUploadFile['arr_original_filename_after']);
                $impFilteredDocumentNameAfter = implode(' | ',$arrUploadFile['arr_filtered_document_name_after']);

                $fileRequestValidated = [
                    'ecrs_id' => $ecrsId,
                    'original_filename_before' => $impOriginalFilenameBefore,
                    'filtered_document_name_before' => $impFilteredDocumentNameBefore,
                    'original_filename_after' => $impOriginalFilenameAfter,
                    'filtered_document_name_after' => $impFilteredDocumentNameAfter,
                    'file_path' => 'machine',
                ];
                $this->commonInterface->saveBeforeAfterFileStorage($fileRequestValidated);

            }
            $conditions = [
                'id' =>  $machinesId
            ];
            $this->resourceInterface->updateConditions(Machine::class,$conditions,$machineRequestValidated);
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

           $machineApprovalValidated = collect($arrMachineApprovalRequest)->flatMap(function ($users,$approvalStatus) use ($request,$ecrsId){
                return collect($users)->map(function ($userId) use ($request,$approvalStatus,&$ecrsId){
                    return [
                        'ecrs_id' => $ecrsId,
                        'machines_id' => $request->machinesId,
                        'rapidx_user_id' => $userId == 0 ? NULL : $userId,
                        'approval_status' => $approvalStatus,
                        'created_at' => now(),
                    ];
                });

            })->toArray();
            MachineApproval::where('machines_id',$machinesId)->delete();
            MachineApproval::insert($machineApprovalValidated);
            $machineApproval =  MachineApproval::whereNotNull('rapidx_user_id')
            ->where('Machines_id', $machinesId)->first();
            if ($machineApproval) {
                $machineApproval->update(['status' => 'PEN']);
                Machine::where('id', $machinesId)->first()
                ->update([
                    'approval_status' => $machineApproval->approval_status,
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
            DB::commit();
            return response()->json(['is_success' => 'true']);
        } catch (Exception $e) {
            DB::rollback();
            throw $e;
        }
    }
    public function saveMachineApproval(Request $request){
        try {
            date_default_timezone_set('Asia/Manila');
            DB::beginTransaction();
            $selectedId = $request->selectedId;
            //Get Current Ecr Approval is equal to Current Session
            $machineApprovalCurrent = MachineApproval::where('machines_id',$selectedId)
            ->whereNotNull('rapidx_user_id')
            ->where('status','PEN')
            ->first();

            $machineCurrent = Machine::findOrFail($selectedId);
            $ecrDetails= Ecr::where('id',$machineCurrent->ecrs_id)->get();

            $createdByEmail= $this->emailInterface->getEmailByRapidxUserId($ecrDetails[0]->created_by ?? '');

            if($machineApprovalCurrent->rapidx_user_id != session('rapidx_user_id')){
                return response()->json(['isSuccess' => 'false','msg' => 'You are not the current approver !'],500);
            }
            //Update the machine Approval Status
            $machineApprovalCurrent->update([
                'status' => $request->status,
                'remarks' => $request->remarks,
            ]);
            //Get the ECR Approval Status & Id, Update the Approval Status as PENDING
            $machineApproval = MachineApproval::where('machines_id',$selectedId)
           ->whereNotNull('rapidx_user_id')
           ->where('status','-')
           ->limit(1)
           ->get(['id','approval_status','rapidx_user_id']);

            if ( count($machineApproval) != 0){
                $currentApproval = $this->emailInterface->getEmailByRapidxUserId($machineApproval[0]->rapidx_user_id);
                $machineApprovalValidated = [
                    'status' => 'PEN',
                ];
                $machineApprovalConditions = [
                    'id' => $machineApproval[0]->id,
                ];
                $this->resourceInterface->updateConditions(MachineApproval::class,$machineApprovalConditions,$machineApprovalValidated);
                //Update the ECR Approval Status
                $enviromentConditions = [
                    'id' => $selectedId,
                ];
                $enviromentValidated = [
                    'approval_status' => $machineApproval[0]->approval_status,
                ];
                $this->resourceInterface->updateConditions(Machine::class,$enviromentConditions,$enviromentValidated);
                //Send Approval Email
                $to = $currentApproval['email'] ?? '';
                $from = $createdByEmail['email'] ?? '';
                $subject = "FOR APPROVAL: MACHINE (4M)";
                $from_name = "4M Change Control Management System";
                $msg = $this->emailInterface->ecrEmailMsgByCategory($machineCurrent->ecrs_id,'MACHINE');
            }else{
                $enviromentConditions = [
                    'id' => $selectedId,
                ];
                $enviromentValidated = [
                    'status' => 'PMIAPP',
                    'approval_status' => 'EXQC',
                ];
                $this->resourceInterface->updateConditions(Machine::class,$enviromentConditions,$enviromentValidated);
                //Send APPROVED Email to Requestor
                $to = $requestedBy['email'] ?? '';
                $currentSession = $this->emailInterface->getEmailByRapidxUserId( session('rapidx_user_id'));
                $from = 'issinfoservice@pricon.ph';
                $from_name = "4M Change Control Management System";
                $subject = "APPROVED: MACHINE (4M CMS)";
                $header = "Your MACHINE 4M  has been APPROVED";
                $msg = $this->emailInterface->ecrEmailMsgByCategoryHeader($machineCurrent->ecrs_id,$header);
            }
             //DISAPPROVED ECR
             if($request->status === "DIS"){
                $enviromentConditions = [
                    'id' => $selectedId,
                ];
                $enviromentValidated = [
                    'status' => 'DIS',
                    'approval_status' => 'DIS', //Repeat the status
                ];
                $this->resourceInterface->updateConditions(Machine::class,$enviromentConditions,$enviromentValidated);
                //Send DISAPPROVED Email to Requestor
                $to = $requestedBy['email'] ?? '';
                $currentSession = $this->emailInterface->getEmailByRapidxUserId( session('rapidx_user_id'));
                $from = $currentSession;
                $from_name = "4M Change Control Management System";
                $subject = "DISAPPROVED: MACHINE (4M CMS)";
                $header = "Your MACHINE 4M has been DISAPPROVED";
                $msg = $this->emailInterface->ecrEmailMsgByCategoryHeader($machineCurrent->ecrs_id,$header);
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
    public function loadMachineApproverSummaryId (Request $request){
        try {
            $machinesId = $request->machinesId ?? "";
            $data = [];
            $relations = [
                'rapidx_user'
            ];
            $conditions = [
                'machines_id' => $machinesId
            ];
            $machineApproval = $this->resourceInterface->readCustomEloquent(MachineApproval::class,$data,$relations,$conditions);
            $machineApproval = $machineApproval
            ->whereNotNull('rapidx_user_id')
            ->orderBy('id','asc')
            ->whereNull('deleted_at')
            ->get();
            return DataTables($machineApproval)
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
    public function loadEcrMachineByStatus(Request $request){
        try {
            $adminAccess = $request->adminAccess;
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
                'machine.machine_approvals_pending',
                'rapidx_user_created_by',
                'machine',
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
                $ecr->whereHas('machine',function($query) use ($statusArray){
                    // if is adminAccess exist deactivate the session condition
                    $query->whereIn('status', $statusArray);
                });
            }

            if( blank($adminAccess) && blank($statusArray) ){
                $ecr->whereHas('machine.machine_approvals_pending',function($query){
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
            //     $data = [];
            //     $relations = [
            //         'pmi_approvals_pending',
            //         'machine',
            //     ];
            //     $conditions = [
            //         'status' => 'OK',
            //         'category' => $request->category
            //     ];
            //     $ecr = $this->resourceInterface->readCustomEloquent(Ecr::class,$data,$relations,$conditions);
            //     // Check PMI approvals instead
            //     $ecr->whereHas('pmi_approvals_pending', function ($query) {
            //         $query->where('status', 'PEN')
            //         ->where('rapidx_user_id',session('rapidx_user_id'));
            //     });
            // }
            if ( blank($adminAccess) || $adminAccess === 'pmi') {
                $data = [];
                $relations = [
                    // 'pmi_approvals_pending.rapidx_user',
                    // 'machine.man_approvals_pending.rapidx_user',
                    // 'ecr_detail.dropdown_master_detail_description_of_change',
                    // 'ecr_detail.dropdown_master_detail_reason_of_change',
                    'pmi_approvals_pending.rapidx_user',
                    'machine.machine_approvals_pending.rapidx_user',
                    'ecr_detail.dropdown_master_detail_description_of_change',
                    'ecr_detail.dropdown_master_detail_reason_of_change',
                ];
                $conditions = [
                    'status' => 'OK',
                    'category' => $request->category,
                ];

                $ecr = $this->resourceInterface->readCustomEloquent(Ecr::class, $data, $relations, $conditions);

                $ecr->whereHas('machine', function ($query) {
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
            // $ecr->get();
            return DataTables($ecr)
            ->addColumn('get_actions',function ($row) use ($request){
                // Dropdown menu links
                $machineStatus = $row->machine->status ?? "";
                $pmiApprovalsPending = $row->pmi_approvals_pending[0]->rapidx_user->id ?? "";
                $currentApprover = $row->machine->machine_approvals_pending[0]['rapidx_user']['id'] ?? '';

                $result = "";
                $result .= '<center>';
                $result .= '<div class="btn-group dropstart mt-4">';
                $result .= '<button type="button" class="btn btn-secondary dropdown-toggle btn-sm" data-bs-toggle="dropdown" aria-expanded="false">';
                $result .= '    Action';
                $result .= '</button>';
                $result .= '<ul class="dropdown-menu">';
                if($machineStatus === 'EXDISPO' || $machineStatus === 'EXDISAPP' || $machineStatus === 'OK'){
                    //Upload External Disposition
                    $result .= '<li><button class="dropdown-item" type="button" ecrs-id="'.$row->id.'" id="btnSaveDisposition"><i class="fa-solid fa-edit"></i> &nbsp;Add/Edit Disposition</button></li>';
                    $result .= '<li><button class="dropdown-item" type="button" machines-id="'.$row->machine->id.'" ecrs-id="'.$row->id.'" machine-status= "'.$machineStatus.'" id="btnViewMachineById"><i class="fa-solid fa-eye"></i> &nbsp;View/Approval</button></li>';
                    return $result;
                }

                if($row->created_by === session('rapidx_user_id')){
                    $result .= '   <li><button class="dropdown-item" type="button" machines-id="'.$row->machine->id.'" ecrs-id="'.$row->id.'" machine-status= "'.$machineStatus.'" id="btnGetEcrId"><i class="fa-solid fa-edit"></i> &nbsp;Edit</button></li>';
                }
                if($pmiApprovalsPending === session('rapidx_user_id') || $currentApprover ===  session('rapidx_user_id') || session('rapidx_department_id') === 22 || session('rapidx_department_id') === 1 || $row->created_by === session('rapidx_user_id') ){
                    $result .= '<li><button class="dropdown-item" type="button" machines-id="'.$row->machine->id.'" ecrs-id="'.$row->id.'" machine-status= "'.$machineStatus.'" id="btnViewMachineById"><i class="fa-solid fa-eye"></i> &nbsp;View/Approval</button></li>';
                }
                $result .= '</ul>';
                $result .= '</div>';
                $result .= '</center>';
                return $result;
            })
            ->addColumn('get_status',function ($row) use($request){
                $machineStatus = $row->machine->status ?? "";
                $currentApprover = $row->machine->machine_approvals_pending[0]['rapidx_user']['name'] ?? '';
                $getStatus = $this->commonInterface->getStatus4m($machineStatus);
                $result = '';
                $result .= '<center>';
                $result .= '<span class="'.$getStatus['bgStatus'].'"> '.$getStatus['status'].' </span>';
                $result .= '<br>';
                $getApprovalStatus = $this->getApprovalStatus($row->machine->approval_status);
                if($row->status != 'DIS' && $currentApprover != ''){
                    $result .= '<span class="badge rounded-pill bg-danger"> '.$getApprovalStatus['approvalStatus'].' '.$currentApprover.' </span>';
                }
                if( $machineStatus === 'PMIAPP' ){ //TODO: Last Status PMI Internal
                    $currentApprover = $row->pmi_approvals_pending[0]['rapidx_user']['name'] ?? '';
                    $approvalStatus = $row->machine->approval_status;
                    $getPmiApprovalStatus = $this->commonInterface->getPmiApprovalStatus($approvalStatus);
                    $result .= '<span class="badge rounded-pill bg-danger"> '.$getPmiApprovalStatus['approvalStatus'].' '.$currentApprover.' </span>';
                }
                if($machineStatus == "RUP"){
                    $result .= $row->rapidx_user_created_by->name ?? '';
                }
                $result .= '</center>';
                $result .= '</br>';
                return $result;
            })
            ->addColumn('get_attachment',function ($row) use ($request){
                $machineStatus = $row->machine->status ?? "";
                $result = '';
                $result .= '<center>';
                $result .= '<a class="btn btn-outline-danger btn-sm mr-1 mt-3" type="button" machine-id="'.$row->machine->id.'" selected-ecrs-id-encrypted = "'.encrypt($row->id).'"  ecrs-id="'.$row->id.'" machine-status= "'.$machineStatus.'"  internal-external="'.$row->internal_external.'"  id="btnViewMachineRef"><i class="fa-solid fa-download"></i>Attachment</a>';
                $result .= '</center>';
                return $result;
            })
            ->addColumn('get_details',function ($row) use($request){
                $date = Carbon::parse($row->machine->created_at); //String to Object Date conversion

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
    public function getMachineRefById(Request $request){
        try {
            $machinesId = $request->machinesId;
            $conditions = [
                'id' => $machinesId,
            ];
            $data = $this->resourceInterface->readCustomEloquent(Machine::class,[],[],$conditions);
            $machineRefById = $data
            ->get([
                'id',
                'ecrs_id',
                'original_filename_before',
                'original_filename_after',
            ]);
            $externalDispoConditions = [
                'ecrs_id' => $request->ecrsId,
            ];
            $externalDispoData = $this->resourceInterface->readCustomEloquent(ExternalDisposition::class,[],[],$externalDispoConditions);
            $externalDispoEcrsId = $externalDispoData
            ->get([
                'id',
                'ecrs_id',
                'original_filename',
            ]);
            if ( filled($machineRefById) ){
                $arrMethodRefResponse = [
                    'originalFilenameBefore'=> explode(' | ',$machineRefById[0]->original_filename_before),
                    'originalFilenameAfter'=> explode(' | ',$machineRefById[0]->original_filename_after),
                    'methodsId'=> encrypt($machineRefById[0]->id),
                ];
            }
            if ( filled($externalDispoEcrsId) ){
                $arrExternalDispoResponse = [
                    'originalFilenameExternalDisposition'=> explode(' | ',$externalDispoEcrsId[0]->original_filename),
                    'ecrsId'=> encrypt($externalDispoEcrsId[0]->ecrs_id),
                ];
            }
            return response()->json(['isSuccess' => 'true' ,array_merge($arrMethodRefResponse??[],$arrExternalDispoResponse??[])]);
        } catch (Exception $e) {
            throw $e;
        }
    }
    public function viewMachineRef(Request $request){
        try {
            $machinesId = decrypt($request->machinesId);
            $conditions = [
                'id' => $machinesId,
            ];
            $data = $this->resourceInterface->readCustomEloquent(Machine::class,[],[],$conditions);
            $materialRefById = $data
            ->get([
                'filtered_document_name_before',
                'filtered_document_name_after',
                'file_path',
            ]);

            if( filled($materialRefById) ){
                if ($request->imageType === "before"){
                   $arrFilteredDocumentName = explode(' | ' ,$materialRefById[0]->filtered_document_name_before);
                    $selectedFilteredDocumentName =  $arrFilteredDocumentName[$request->index];
                    $filePathWithEcrsId = $materialRefById[0]->file_path."/".$machinesId."/". "$request->imageType"."/".$selectedFilteredDocumentName;
                    $filePath = "app/public/".$filePathWithEcrsId."";
                }
                if ($request->imageType === "after"){
                    $arrFilteredDocumentName = explode(' | ' ,$materialRefById[0]->filtered_document_name_after);
                    $selectedFilteredDocumentName =  $arrFilteredDocumentName[$request->index];
                    $filePathWithEcrsId = $materialRefById[0]->file_path."/".$machinesId."/". "$request->imageType"."/".$selectedFilteredDocumentName;
                    $filePath = "app/public/".$filePathWithEcrsId."";
                }
                // $this->commonInterface->viewImageFile($filePath);
                $path = storage_path($filePath);
                if (!file_exists($path)) {
                    abort(404, 'Image not found');
                }
                return response()->file($path);
            }
        } catch (Exception $e) {
            throw $e;
        }
    }
    public function downloadInternalMachine(Request $request){
        try {

            $iqc_dropdown_category_section = 'TS';
            $test = 'test';
            return Excel::download(
                new InternalMachineExport($test),
                $iqc_dropdown_category_section . "4M.xlsx"
            );
        } catch (Exception $e) {
            throw $e;
        }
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
