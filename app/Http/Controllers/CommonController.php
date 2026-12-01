<?php

namespace App\Http\Controllers;

use Mail;
use Helpers;
use App\Models\Ecr;
use App\Models\Man;
use App\Models\User;
use App\Models\Method;
use App\Models\Machine;
use App\Models\Material;
use App\Models\EcrDetail;
use App\Models\ManDetail;
use App\Exports\EcrExport;
use App\Models\RapidxUser;
use App\Models\EcrApproval;
use App\Models\Environment;
use App\Models\ManApproval;
use App\Models\PmiApproval;
use App\Models\RapidMailer;
use Illuminate\Http\Request;
use App\Models\MethodApproval;
use App\Models\MachineApproval;
use App\Models\MaterialApproval;
use App\Interfaces\FileInterface;
use App\Models\SpecialInspection;
use App\Exports\ExternalCcmExport;
use App\Exports\InternalCcmExport;
use App\Interfaces\EmailInterface;
use Illuminate\Support\Facades\DB;
use App\Interfaces\CommonInterface;
use App\Models\ExternalDisposition;
use Maatwebsite\Excel\Facades\Excel;
use App\Interfaces\ResourceInterface;
use App\Models\BeforeAfterFileStorage;
use App\Http\Requests\SpecialInspectionRequest;


class CommonController extends Controller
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

    public function saveSpecialInspection(SpecialInspectionRequest $specialInspectionRequest){
        try {
            date_default_timezone_set('Asia/Manila');
            DB::beginTransaction();
            if( isset($specialInspectionRequest->special_inspections_id)){ //Edit
                $specialInspectionRequestValidated = $specialInspectionRequest->validated();
                $conditions = [
                    'id' => $specialInspectionRequest->special_inspections_id
                ];
                $specialInspectionRequestValidated['updated_by'] = session('rapidx_user_id');
                $this->resourceInterface->updateConditions(SpecialInspection::class,$conditions,$specialInspectionRequestValidated);
                //nmodify
                ManApproval::updateOrCreate(
                    ['ecrs_id' => $specialInspectionRequest->ecrs_id,
                    'approval_status' => 'QCSECHEAD',
                    ],
                    [
                        'status' => 'PEN',
                        'rapidx_user_id' => $specialInspectionRequest->lqc_section_head,
                    ]
                );
                $conditions = [
                    'ecrs_id' => $specialInspectionRequest->ecrs_id
                ];
                $dateUpdate = [
                    'status' => 'FORAPP',
                    'approval_status' => 'QCSECHEAD',
                ];
                $this->resourceInterface->updateConditions(Man::class,$conditions,$dateUpdate);

              /**

                //Send APPROVED Email to Requestor
                    $currentApproval = $this->emailInterface->getEmailByRapidxUserId($specialInspectionRequest->lqc_section_head ?? '');
                    $createdByEmail= $this->emailInterface->getEmailByRapidxUserId(session(rapidx_user_id) ?? '' );
                    $to = $currentApproval['email'] ?? '';
                    $from = $createdByEmail['email'] ?? '';
                    $from_name = "4M Change Control Management System";
                    $subject = "FOR APPROVAL";
                    $header = "Please see the 4M for your approval.';
                    $msg = $this->emailInterface->ecrEmailMsgByCategoryHeader($pmiInternalApprovalCurrent->ecrs_id,$header);
               return $emailData = [
                    "to" =>$to,
                    "cc" =>"",
                    "bcc" =>"mclegaspi@pricon.ph,jggabuat@pricon.ph",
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
                */
            }else{ //Add
                $specialInspectionRequestValidated = $specialInspectionRequest->validated();
                $specialInspectionRequestValidated['created_at'] = now();
                $specialInspectionRequestValidated['created_by'] = session('rapidx_user_id');
                $this->resourceInterface->create(SpecialInspection::class,$specialInspectionRequestValidated);
            }
            DB::commit();
            return response()->json(['is_success' => 'true']);
        } catch (Exception $e) {
            DB::rollback();
            throw $e;
        }
    }
    public function savePmiInternalApproval(Request $request){
        try {
            date_default_timezone_set('Asia/Manila');
            DB::beginTransaction();
            $ecrsId = $request->ecrsId;
            //Get Current Ecr Approval is equal to Current Session
            $pmiInternalApprovalCurrent = PmiApproval::where('ecrs_id',$ecrsId)
            ->whereNotNull('rapidx_user_id')
            ->where('status','PEN')
            ->first();

            if($pmiInternalApprovalCurrent->rapidx_user_id != session('rapidx_user_id')){
                return response()->json(['isSuccess' => 'false','msg' => 'You are not the current approver !'],500);
            }
           $isEcrDetailsActiveCount = EcrDetail::where('ecrs_id',$ecrsId)
            ->whereNull('deleted_at');
            // ->count();
             $ecrRequired = [
               "type_of_part",
               "change_imp_date",
               "doc_sub_date",
               "doc_to_be_sub",
               "customer_approval",
            ];
            collect($ecrRequired)->each(function ($rowEcrRequired) use ($isEcrDetailsActiveCount) {
                $isEcrDetailsActiveCount->whereNotNull($rowEcrRequired);
            });
            $isEcrDetailsActiveCount->count();
            if($isEcrDetailsActiveCount === 0){
                return response()->json(['isSuccess' => 'false','msg' => 'Please complete the Ecr Details Above, TypeOfPart,Change Imp Date, etc !'],500);
            }

            //Get the ECR Category
            $ecr = Ecr::where('id',$ecrsId)
            ->whereNull('deleted_at')
            ->limit(1)
            ->get();
            $createdByEmail= $this->emailInterface->getEmailByRapidxUserId($ecr[0]->created_by ?? '');

            $isCategory = $ecr[0]->category;

            if($isCategory == 'Environment'){
               $ecrDetail =  $this->resourceInterface->readCustomEloquent(EcrDetail::class,[],[],[
                'ecrs_id' => $ecrsId
               ]);
                $ecrDetail->whereNull('deleted_at');
                $ecrDetail->count();
               if($ecrDetail === 0){
                    return response()->json(['isSuccess' => 'false','msg' => 'Please update the ECR Details Above!'],500);
               }
            }

            switch ($isCategory) {
                case 'Man':
                    $currentModel = Man::class;
                    break;
                case 'Material':
                    $currentModel = Material::class;
                    break;
                case 'Machine':
                    $currentModel = Machine::class;
                    break;
                case 'Method':
                    $currentModel = Method::class;
                    break;
                case 'Environment':
                    $currentModel = Environment::class;
                    break;
                default:
                    return response()->json(['isSuccess' => 'false','msg' => 'Unknown Model!'],500);
                    break;
            }
            $ecrDetails= Ecr::where('id',$ecrsId)->get(['id','approval_status','status','category','ecr_no','created_by']);

            $requestedBy = $this->emailInterface->getEmailByRapidxUserId($ecrDetails[0]->created_by);

            //DISAPPROVED ECR EMAIL NOTIF
            if($request->status === "DIS"){
                $categoryConditions = [
                    'ecrs_id' => $ecrsId,
                ];
                $categoryRequestValidated = [
                    'status' => 'DIS',
                    'approval_status' => 'PB',
                ];
                $this->resourceInterface->updateConditions($currentModel,$categoryConditions,$categoryRequestValidated);
                //Get the ECR Approval Status & Id, Update the Approval Status as PENDING
                $pmiInternalApproval = PmiApproval::where('ecrs_id',$ecrsId)
                ->whereNotNull('rapidx_user_id')
                ->where('status','PEN')
                ->limit(1)
                ->get();
                $pmiInternalApprovalValidated = [
                    'status' => 'DIS',
                    'remarks' => $request->remarks,
                ];
                $pmiInternalApprovalConditions = [
                    'id' => $pmiInternalApproval[0]->id,
                ];
                $this->resourceInterface->updateConditions(PmiApproval::class,$pmiInternalApprovalConditions,$pmiInternalApprovalValidated);
                 //Send DISAPPROVED Email to Requestor
                 $to = $requestedBy['email'] ?? '';
                 $currentSession = $this->emailInterface->getEmailByRapidxUserId( session('rapidx_user_id'));
                 $from = $currentSession['email'] ?? '';
                 $from_name = "4M Change Control Management System";
                 $subject = "DISAPPROVED: " .$ecr[0]->category. " (4M CMS)";
                 $header = "Your " .$ecr[0]->category. " 4M has been DISAPPROVED";
                 $msg = $this->emailInterface->ecrEmailMsgByCategoryHeader($pmiInternalApprovalCurrent->ecrs_id,$header);

                 //Array Send Email
                $emailData = [
                     "to" =>$to,
                     "cc" =>"",
                     "bcc" =>"mclegaspi@pricon.ph,jggabuat@pricon.ph",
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
            //Get Current Status
            $pmiInternalApprovalCurrent->update([
                'status' => $request->status,
                'remarks' => $request->remarks,
            ]);
            //Get the ECR Approval Status & Id, Update the Approval Status as PENDING
            $pmiInternalApproval = PmiApproval::where('ecrs_id',$ecrsId)
           ->whereNotNull('rapidx_user_id')
           ->where('status','-')
           ->limit(1)
           ->get();
           //APPROVED EMAIL NOTIF
            if ( count($pmiInternalApproval) === 0){
                $categoryConditions = [
                    'ecrs_id' => $ecrsId,
                ];
                if($ecr[0]->internal_external === "External"){
                    $categoryRequestValidated = [
                        'status' => 'EXDISPO',
                        'approval_status' => 'EXDISPO',
                    ];
                }
                if($ecr[0]->internal_external === "Internal"){
                    $categoryRequestValidated = [
                        'status' => 'OK',
                        'approval_status' => 'OK',
                    ];
                }
                $this->resourceInterface->updateConditions($currentModel,$categoryConditions,$categoryRequestValidated);
                   //Send APPROVED Email to Requestor
                $to = $requestedBy['email'] ?? '';
                $currentSession = $this->emailInterface->getEmailByRapidxUserId( session('rapidx_user_id'));
                $from = 'issinfoservice@pricon.ph';
                $from_name = "4M Change Control Management System";
                // $subject = "APPROVED: MACHINE (4M CMS)";
                // $header = "Your MACHINE 4M  has been APPROVED";
                $subject = "APPROVED: " .$ecr[0]->category. " 4M";
                 $header = "Your" .$ecr[0]->category. ' 4M has been APPROVED.';
                $msg = $this->emailInterface->ecrEmailMsgByCategoryHeader($pmiInternalApprovalCurrent->ecrs_id,$header);
            }
            //Update next approval EMAIL NOTIF
            if ( count($pmiInternalApproval) != 0){
                $currentApproval = $this->emailInterface->getEmailByRapidxUserId($pmiInternalApproval[0]->rapidx_user_id);

                $pmiInternalApprovalValidated = [
                    'status' => 'PEN',
                ];
                $pmiInternalApprovalConditions = [
                    'id' => $pmiInternalApproval[0]->id,
                ];
                $this->resourceInterface->updateConditions(PmiApproval::class,$pmiInternalApprovalConditions,$pmiInternalApprovalValidated);
                //Update the ECR Approval Status
                $categoryConditions = [
                    'ecrs_id' => $ecrsId,
                ];
                $categoryRequestValidated = [
                    'approval_status' => $pmiInternalApproval[0]->approval_status,
                ];
                $this->resourceInterface->updateConditions($currentModel,$categoryConditions,$categoryRequestValidated);

                 //Send APPROVED Email to Requestor
                 $to = $currentApproval['email'] ?? '';
                 $from = $createdByEmail['email'] ?? '';
                 $from_name = "4M Change Control Management System";
                 $subject = "FOR PMI Internal APPROVAL: " .$ecr[0]->category. " 4M";
                 $header = "Please see the" .$ecr[0]->category. ' 4M for your approval.';
                 $msg = $this->emailInterface->ecrEmailMsgByCategoryHeader($pmiInternalApprovalCurrent->ecrs_id,$header);
            }
            $emailData = [
                "to" =>$to,
                "cc" =>"",
                "bcc" =>"mclegaspi@pricon.ph,jggabuat@pricon.ph",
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
            return response()->json(['is_success' => 'true']);
        } catch (Exception $e) {
            DB::rollback();
            throw $e;
        }
    }
    public function saveExternalDisposition(Request $request){
        try {
            date_default_timezone_set('Asia/Manila');
            DB::beginTransaction();
            $ecrsId = $request->ecrsId;
           $dispositionStatus = $request->status;
            $ecr = Ecr::find($ecrsId,['category']);
            switch ($ecr->category) {
                case 'Man':
                    $model = Man::class;
                    break;
                case 'Material':
                    $model = Material::class;
                    break;
                case 'Machine':
                    $model = Machine::class;
                    break;
                case 'Method':
                    $model = Method::class;
                    break;
                case 'Environment':
                    $model = Environment::class;
                    break;
                default:
                    return response()->json(['isSuccess' => 'false','Invalid Category'],500);
                    break;
            }
            if($request->hasfile('externalDisposition') ){
                $excelFileParams = [
                   'txtDocuReference' => $request->externalDisposition,
                   'ecrsId' => $ecrsId,
                   'path' =>  'external_disposition/'.$ecr->category
                ];
                $arrUploadFile = $this->commonInterface->excelFileUpload($excelFileParams);
                $impOriginalFilename = implode(' | ',$arrUploadFile['arr_original_filename']);
                $impFilteredDocumentName = implode(' | ',$arrUploadFile['arr_filtered_document_name']);
                $dispositionRequestValidated['original_filename'] = $impOriginalFilename;
                $dispositionRequestValidated['filtered_document_name'] = $impFilteredDocumentName;
                $dispositionRequestValidated['filtered_document_name'] = $impFilteredDocumentName;
                $dispositionRequestValidated['file_path'] = $ecr->category;
            }
            $dispositionRequestValidated['status'] = $dispositionStatus;
            $dispositionRequestValidated['updated_by'] = session('rapidx_user_id');
            $dispositionRequestValidated['remarks'] = $request->remarks;

            $externalDisposition = ExternalDisposition::where('ecrs_id',$ecrsId)
            ->whereNull('deleted_at')
            ->count();
            if($externalDisposition === 0 ){
                $dispositionRequestValidated['ecrs_id'] = $ecrsId;
                $dispositionRequestValidated['created_at'] = now();
                $this->resourceInterface->create(ExternalDisposition::class,$dispositionRequestValidated);
            }else{
                $this->resourceInterface->updateConditions(ExternalDisposition::class,[
                    'ecrs_id' =>  $ecrsId
                 ],$dispositionRequestValidated);
            }
            // Save External Dispo File
            $this->resourceInterface->updateConditions($model,[
                'ecrs_id' => $ecrsId
            ],[
                'status' => $dispositionStatus === 'accept' ? 'OK' : 'EXDISAPP',
                'approval_status' =>  $dispositionStatus === 'accept' ? 'OK' : 'EXDISAPP',
            ]);
            DB::commit();
            return response()->json(['isSuccess' => 'true']);
        } catch (Exception $e) {
            DB::rollback();
            throw $e;
        }
    }
    public function loadSpecialInspectionByEcrId(Request $request){
        try {
           $ecrsId = $request->ecrsId ?? "";
            $data = [];
            $relations = [
                'rapidx_user'
            ];
            $conditions = [
                'ecrs_id' => $ecrsId
            ];
            $data = $this->resourceInterface->readCustomEloquent(SpecialInspection::class,$data,$relations,$conditions);
            $data->whereNull('deleted_at');
            $specialInspection = $data->get();
            return DataTables($specialInspection)
            ->addColumn('get_actions',function ($row){
                $result = '';
                $result .= '<center>';
                $result .= "<button type='button' class='btn btn-outline-info btn-sm mr-1' special-inspections-id='".$row->id."' id='btnGetSpecialInspectionId'> <i class='fa-solid fa-pen-to-square'></i></button>";
                $result .= '</center>';
                return $result;
            })
            ->addColumn('get_inspector',function ($row){
                $result = '';
                $result .= '<center>';
                $result .= $row->inspector?? "---";
                $result .= '</center>';
                return $result;
            })
            ->addColumn('get_sec_head',function ($row){
                $result = '';
                $result .= '<center>';
                $result .= $row->rapidx_user['name'] ?? "---";
                $result .= '</center>';
                return $result;
            })
            ->rawColumns([
                'get_actions',
                'get_inspector',
                'get_sec_head',
            ])
            ->make(true);
            return response()->json(['is_success' => 'true']);
        } catch (Exception $e) {
            throw $e;
        }
}
    public function loadPmiInternalApprovalSummary(Request $request){
        try {
            $ecrsId = $request->ecrsId ?? "";
            $data = [];
            $relations = [
                'rapidx_user'
            ];
            $conditions = [
                'ecrs_id' => $ecrsId
            ];
            $pmiApproval = $this->resourceInterface->readCustomEloquent(PmiApproval::class,$data,$relations,$conditions);
            $pmiApproval = $pmiApproval
            ->whereNotNull('rapidx_user_id')
            ->whereNull('deleted_at')
            ->orderBy('counter','asc')
            ->get();
            return DataTables($pmiApproval)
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
                $getApprovalStatus = $this->commonInterface->getPmiApprovalStatus($row->approval_status);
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
            return response()->json(['is_success' => 'true']);
        } catch (Exception $e) {
            throw $e;
        }
    }
    public function getRapidxUserByIdOpt(Request $request){
        try {
            $rapidxUserDeptGroup = $request->rapidxUserDeptGroup ?? "N/A";
            $isApprover = $request->isApprover ?? "N/A";
            $rapidxUserDeptGroupQuery = $rapidxUserDeptGroup === "N/A" ? '': 'AND departments.department_group = "'.$rapidxUserDeptGroup.'"';

            $userApprover = User::where('roles','APP')->get();
            $userApproverCollection = collect($userApprover);
            $userApproverCollectionImplode = $userApproverCollection->pluck('rapidx_user_id')->implode(', ');
            $rapidxUserIdGroupQuery = $isApprover === "N/A" ? '': 'AND users.id IN('.$userApproverCollectionImplode.')';
            if($isApprover === "true"){
                $rapidxUserById = DB::connection('mysql_rapidx')->select('SELECT users.*,user_accesses.
                    module_id,departments.department_name,departments.department_group
                    FROM  users
                    LEFT JOIN user_accesses user_accesses ON user_accesses.user_id = users.id
                    LEFT JOIN departments departments ON departments.department_id = users.department_id
                    WHERE 1=1
                    -- AND departments.department_group = "'.$request->rapidxUserDeptGroup.'"
                    '.$rapidxUserDeptGroupQuery.'
                    '.$rapidxUserIdGroupQuery.'
                    AND users.user_stat = 1
                    AND user_accesses.module_id = 46'
                );
                if(count ($rapidxUserById) > 0){
                    return response()->json(['isSuccess' => 'true','rapidxUserById'=>$rapidxUserById]);
                }
                return response()->json(['isSuccess' => 'false','rapidxUserById'=>[],'msg' => 'User Not Found !',],500);
            }

            $rapidxUserById = DB::connection('mysql_rapidx')->select('SELECT users.*,user_accesses.
                module_id,departments.department_name,departments.department_group
                FROM  users
                LEFT JOIN user_accesses user_accesses ON user_accesses.user_id = users.id
                LEFT JOIN departments departments ON departments.department_id = users.department_id
                WHERE 1=1
                -- AND departments.department_group = "'.$request->rapidxUserDeptGroup.'"
                '.$rapidxUserDeptGroupQuery.'
                AND users.user_stat = 1
                AND user_accesses.module_id = 46'
            );
            if(count ($rapidxUserById) > 0){
                return response()->json(['isSuccess' => 'true','rapidxUserById'=>$rapidxUserById]);
            }
            return response()->json(['isSuccess' => 'false','rapidxUserById'=>[],'msg' => 'User Not Found !',],500);
        } catch (Exception $e) {
            return response()->json(['isSuccess' => 'false', 'exceptionError' => $e->getMessage()]);
        }
    }
    public function getNoModuleRapidxUserByIdOpt(Request $request){
        try {
            $rapidxUserById = DB::connection('mysql_rapidx')->select('SELECT users.id,users.name
                FROM  users users
                LEFT JOIN user_accesses user_accesses ON user_accesses.user_id = users.id
                WHERE 1=1
                AND user_stat = 1
                -- AND user_accesses.user != users.id
                GROUP BY users.id,users.name
                '
            );
            if(count ($rapidxUserById) > 0){
                return response()->json(['isSuccess' => 'true','rapidxUserById'=>$rapidxUserById]);
            }
            return response()->json(['isSuccess' => 'false','rapidxUserById'=>[],'msg' => 'User Not Found !',],500);
        } catch (Exception $e) {
            return response()->json(['isSuccess' => 'false', 'exceptionError' => $e->getMessage()]);
        }
    }
    public function getCurrentApproverSession(Request $request){
        try {
            switch  ($request->approvalType) {
                case 'ecrApproval':
                    $currentModel = EcrApproval::class;
                    $conditions = [
                        'ecrs_id' => $request->selectedId,
                        'status' => 'PEN',
                    ];
                    $data = [
                        'rapidx_user_id'
                    ];
                    break;
                case 'manApproval':
                    $currentModel = ManApproval::class;
                    $conditions = [
                        'ecrs_id' => $request->selectedId,
                        'status' => 'PEN',
                    ];
                    $data = [
                        'rapidx_user_id'
                    ];

                    break;
                case 'materialApproval':
                    $currentModel = MaterialApproval::class;
                    $conditions = [
                        'materials_id' => $request->selectedId,
                        'status' => 'PEN',
                    ];
                    $data = [
                        'rapidx_user_id'
                    ];
                    break;
                case 'machineApproval':
                    $currentModel = MachineApproval::class;
                    $conditions = [
                        'machines_id' => $request->selectedId,
                        'status' => 'PEN',
                    ];
                    $data = [
                        'rapidx_user_id'
                    ];
                    break;
                case 'methodApproval':
                    $currentModel = MethodApproval::class;
                    $conditions = [
                        'methods_id' => $request->selectedId,
                        'status' => 'PEN',
                    ];
                    $data = [
                        'rapidx_user_id'
                    ];
                    break;
                case 'pmiApproval':
                    $currentModel = PmiApproval::class;
                    $conditions = [
                        'ecrs_id' => $request->selectedId,
                        'status' => 'PEN',
                    ];
                    $data = [
                        'rapidx_user_id'
                    ];
                    break;
                default:
                    //TODO:Error Handling
                    break;
            }
            // return $currentModel;
            $relations = [];
            $approvalQuery = $this->resourceInterface->readCustomEloquent($currentModel,$data,$relations,$conditions);
            $approval = $approvalQuery
            ->whereNull('deleted_at')
            ->whereNotNull('rapidx_user_id')
            ->get();
          if( count($approval) ){
            $isSessionApprover =  session('rapidx_user_id') ===  $approval[0]->rapidx_user_id ? true: false ;
          }
            // $approval[0]->rapidx_user_id;
            return response()->json(['isSuccess' => 'true','isSessionApprover'=>$isSessionApprover ?? false,'type'=>$currentModel]);
        } catch (Exception $e) {
            throw $e;
        }
    }
    public function getCurrentPmiInternalApprover(Request $request){
        try {
            $conditions = [
                'ecrs_id' => $request->ecrsId, //TODO: Ecr Id
                'status' => 'PEN',
            ];
            $data = [
                'rapidx_user_id'
            ];
            $relations = [

            ];
            $ecrApprovalQuery = $this->resourceInterface->readCustomEloquent(PmiApproval::class,$data,$relations,$conditions);
            $ecrApprovalQuery->whereNull('deleted_at');
            $ecrApproval =  $ecrApprovalQuery->get();
            $isSessionPmiInternalApprover =  session('rapidx_user_id') ===  $ecrApproval[0]->rapidx_user_id ? true: false ;
            return response()->json(['isSuccess' => 'true','isSessionPmiInternalApprover'=>$isSessionPmiInternalApprover]);
        } catch (Exception $e) {
            throw $e;
        }
    }
    public function getSpecialInspectionById(Request $request){
        try {
            $conditions = [
                'id' => $request->specialInspectionsId,
            ];
            $data = [];
            $relations = [];
            $data = $this->resourceInterface->readCustomEloquent(SpecialInspection::class,$data,$relations,$conditions);
            $data->whereNull('deleted_at');
            $specialInspection =  $data->get();
            return response()->json(['isSuccess' => 'true','specialInspection'=>$specialInspection[0]]);
        } catch (Exception $e) {
            throw $e;
        }
    }
    public function getApprovalStatus($approval_status){
        try {
             switch ($approval_status) {
                 case 'PB':
                     $approvalStatus = 'Prepared by:';
                     break;
                 case 'CB':
                     $approvalStatus = 'Checked by:';
                     break;
                 case 'AB':
                     $approvalStatus = 'Approved by:';
                     break;
                 case 'EXQC':
                     $approvalStatus = 'QC Head:';
                     break;
                 case 'EXOH':
                     $approvalStatus = 'QA Head:';
                     break;
                 case 'EXQA':
                     $approvalStatus = 'QMD Head:';
                     break;
                 default:
                     $approvalStatus = '---';
                     break;
             }
             return [
                 'approvalStatus' => $approvalStatus,
             ];
        } catch (Exception $e) {
            throw $e;
        }
    }
    public function downloadExcelByEcrsId(Request $request){
        $iqc_dropdown_category_section = 'TS';
        $ecrsId = decrypt($request->ecrsId);

       $getEcrById = $this->resourceInterface->readWithRelationsConditions(
            Ecr::class,
            [],
            [
                'rapidx_user_created_by',
                'method',
                'method.method_approvals',
                'method.method_approvals.rapidx_user',
                'pmi_approvals',
                'pmi_approvals.rapidx_user',
                'machine',
            ],
            [
                'id' => $ecrsId
            ]
        );
        switch ($getEcrById[0]->category) {
            case 'Method':
                $detailsByCategory = $getEcrById[0]->method;
                break;
            case 'Machine':
                $detailsByCategory = $getEcrById[0]->machine;
                break;
            default:
                # code...
                break;
        }
        $beforeAfterFileStorage =  BeforeAfterFileStorage::where('ecrs_id',$ecrsId)->get();

        $ecrsCategoryDetailsCollection = collect($getEcrById)->flatMap(function ($ecrDetailsRow) use ($detailsByCategory,$beforeAfterFileStorage){
            return [
                'ecrDetails'=> $ecrDetailsRow,
                'detailsByCategory'=> $detailsByCategory,
                'beforeAfterFileStorage'=> $beforeAfterFileStorage
            ];
        });

        return Excel::download(
            new ExternalCcmExport($ecrsCategoryDetailsCollection),
            "EXTERNAL - CHANGE CONTROL APPLICATION REPORT.xlsx"
        );
    }
    public function downloadInternalExcelByEcrsId(Request $request){
        $iqc_dropdown_category_section = 'TS';
        $ecrsId = decrypt($request->ecrsId);

        $ecr = $this->resourceInterface->readCustomEloquent(Ecr::class,[],
        [

            'before_after_file_storage',
            'pmi_approvals.rapidx_user',
            'ecr_approvals.rapidx_user',
            'ecr_details.dropdown_master_detail_description_of_change',
            'ecr_details.dropdown_master_detail_reason_of_change',
            'document_details.rapidx_user_person_in_charge',

            // 4M Relationship
            'man_detail.man_detail_approvals.rapidx_user',
            'material.material_approvals.rapidx_user',
            'machine.machine_approvals.rapidx_user',
            'method.method_approvals.rapidx_user',
            // 'method',
            // 'man_detail',
            // 'material',
            // 'machine',
            // 'environment',
        ],
        [
            'id'=> $ecrsId
        ]);
        // $ecr->whereNotNull('rapidx_user_id');
        $ecr->whereHas('ecr_approvals',function($query) use ($request){
                $query->where('status','APP');
                $query->whereNotNull('rapidx_user_id');
        })
        ->with(['ecr_approvals' => function($query) {
            $query->where('status', 'APP')
                  ->whereNotNull('rapidx_user_id');
        }, 'ecr_approvals.rapidx_user']); // eager load user

        $ecrDetails = $ecr->get();
        $beforeAfterFileStorage =  BeforeAfterFileStorage::where('ecrs_id',$ecrsId)->get();
        // return  $ecrDetails = $ecr->get();
        $ecrCollection = collect($ecrDetails)
        ->flatMap(function ($ecrCollectionRow) use($beforeAfterFileStorage){
            $ecrApprovals = $ecrCollectionRow->ecr_approvals ?? '';
            //Get the Department / Section of the user
            $requestedByDeptCollection = collect($ecrApprovals)->map(function ($ecrApprovalsRow){
                $departmentId = $ecrApprovalsRow->rapidx_user->department_id ?? '';
                return $requestedByDept = $this->commonInterface->getRapidxUserDeptByDeptId($departmentId);
            }); //removed the NULL Value

            // $detailsFourMCollection = $ecrCollectionRow->man_detail->man_detail_approvals ?? $ecrCollectionRow->material->material_approvals ?? $ecrCollectionRow->machine->machine_approvals ?? $ecrCollectionRow->Collection;$method->method_approvals ?? 'NOTEXISTS';
            $detailsFourMCollection = $ecrCollectionRow->man_detail->man_detail_approvals ?? $ecrCollectionRow->material->material_approvals ?? $ecrCollectionRow->machine->machine_approvals ?? $ecrCollectionRow->$method->method_approvals ?? 'NOTEXISTS';
            if($detailsFourMCollection != 'NOTEXISTS'){
                $detailsFourMCollectionFiltered = collect($detailsFourMCollection)->map(function ($detailsFourMRow){
                    return $rapidxUser = $detailsFourMRow?? '';
                })->whereNotNull('rapidx_user_id'); //removed the NULL Value
                $detailsFourMApprovalByDeptCollection = collect($detailsFourMCollectionFiltered)->map(function ($detailsFourMCollectionFilteredRow){
                    $departmentId = $detailsFourMCollectionFilteredRow->rapidx_user->department_id?? '';
                    return  $approvalByDept = $this->commonInterface->getRapidxUserDeptByDeptId($departmentId);
                })->filter(); //removed the NULL Value
            }
            return [
                'detailsFourMCollectionFiltered' => $detailsFourMCollectionFiltered ?? [],
                'detailsFourMApprovalByDeptCollection' => $detailsFourMApprovalByDeptCollection ?? [],
                'requestedByDeptCollection' => $requestedByDeptCollection,
                'ecrCollection' => $ecrCollectionRow,
                'beforeAfterFileStorage' => $beforeAfterFileStorage,

            ];
        });
        // return $ecrCollection;
        return Excel::download(new InternalCcmExport($ecrCollection),"Internal Export.xlsx");
    }

    public function viewExternalDisposition(Request $request){
        return $ecrsId = decrypt($request->ecrsId);
       //TODO : Read the ECR First the get the category eg. external_disposition/Method
        $conditions = [
            'ecrs_id' => $ecrsId,
        ];
        $data = $this->resourceInterface->readCustomEloquent(ExternalDisposition::class,[],[],$conditions);
        $externalDispositionByEcrsId = $data
        ->whereNull('deleted_at')
        ->get([
            'filtered_document_name',
        ]);
        if(count($externalDispositionByEcrsId) != 0){
            $arrFilteredDocumentName = explode(' | ' ,$externalDispositionByEcrsId->filtered_document_name);
            $selectedFilteredDocumentName =  $arrFilteredDocumentName[$request->index];
            $filePathWithEcrsId = $externalDispositionByEcrsId->file_path."/".$ecrsId."/".$selectedFilteredDocumentName;
            $pdfPath = storage_path("app/public/".$filePathWithEcrsId."");
            $this->commonInterface->viewPdfFile($pdfPath);
        }
    }
    public function testEmail(Request $request){ //test
        try {
            $userId = 530;
            $requestedBy = $this->emailInterface->getEmailByRapidxUserId($userId);
            return $msg = $this->emailInterface->ecrEmailMsg(1);
            $test = [
                "to" =>"mclegaspi@pricon.ph",
                "cc" =>"",
                "bcc" =>"cdcasuyon@pricon.ph",
                "from" =>"mrronquez@pricon.ph",
                "from_name" =>"4M Change Control Management System",
                "subject" =>"FOR APPROVAL: Engineering Change Request (ECR)",
                "message" =>  $msg,
                "attachment_filename" => "",
                "attachment" => "",
                "send_date_time" => now(),
                "date_time_sent" => "",
                "date_created" => now(),
                "created_by" => "mclegaspi",
                "system_name" => "rapidx_4M",
            ];
           $this->emailInterface->sendEmail($data);
           return response()->json(['is_success' => 'true']);
        } catch (Exception $e) {
            throw $e;
        }
    }
    public function getApprovalCountByRapidxUserId(Request $request){
        try {
            $rapidxUserId = session('rapidx_user_id');
            $ecrApproval = EcrApproval::
            with('ecr')
            ->whereHas('ecr', function ($query) {
                $query->where('status','!=', 'DIS');
                $query->whereNull('deleted_at');

            })
            ->where('rapidx_user_id',$rapidxUserId)
            ->where('status','PEN')
            ->count();
            $manApproval = ManApproval::
            with('man_detail')
            ->whereHas('man_detail', function ($query) {
                $query->where('status','!=', 'DIS');
                $query->whereNull('deleted_at');

            })
            ->where('rapidx_user_id',$rapidxUserId)
            ->where('status','PEN')
            ->count();
            $materialApproval = MaterialApproval::
            with('material')
            ->whereHas('material', function ($query) {
                $query->where('status','!=', 'DIS');
                $query->whereNull('deleted_at');

            })
            ->where('rapidx_user_id',$rapidxUserId)
            ->where('status','PEN')->count();
            $machineApproval = MachineApproval::
            with('machine')
            ->whereHas('machine', function ($query) {
                $query->where('status','!=', 'DIS');
                $query->whereNull('deleted_at');

            })
            ->where('rapidx_user_id',$rapidxUserId)
            ->where('status','PEN')
            ->count();
            $methodApproval = MethodApproval::
            with('method')
            ->whereHas('method', function ($query) {
                $query->where('status','!=', 'DIS');
                $query->whereNull('deleted_at');

            })
            ->where('rapidx_user_id',$rapidxUserId)
            ->where('status','PEN'
            )->count();

           $pmiApproval = PmiApproval::with(
                'man_detail',
                'material',
                'machine',
                'method',
                'environment',
            )
            ->where('rapidx_user_id',$rapidxUserId)->where('status','PEN')->get();

            //Count PENDING PMI Approval with Relationship
            $relations = ['man_detail', 'material', 'machine', 'method', 'environment'];

            $relationshipCounts = [];

            foreach ($relations as $relation) {
                $relationshipCounts[$relation] = $pmiApproval->filter(function ($item) use ($relation) {
                    return !is_null($item->$relation);
                })->count();
            }


            $pendingEcr = Ecr::where('status','!=','OK')
            ->where('status','!=','DIS')
            ->where('status','!=','EXDISAPP')
            ->where('status','!=','CAN')
            ->whereNull('deleted_at')
            ->count();

            $approvedEcr = Ecr::where('status','OK')
            ->whereNull('deleted_at')
            ->count();

            $pendingMan = Man::where('status','!=','OK')
            ->where('status','!=','DIS')
            ->where('status','!=','EXDISAPP')
            ->where('status','!=','CAN')
            ->whereNull('deleted_at')
            ->count();

            $approvedMan = Man::where('status','OK')
            ->whereNull('deleted_at')
            ->count();

            $pendingMaterial = Material::where('status','!=','OK')
            ->where('status','!=','DIS')
            ->where('status','!=','EXDISAPP')
            ->where('status','!=','CAN')
            ->whereNull('deleted_at')
            ->count();

            $approvedMaterial = Material::where('status','OK')
            ->whereNull('deleted_at')
            ->count();

            $pendingMethod = Method::where('status','!=','OK')
            ->where('status','!=','DIS')
            ->where('status','!=','EXDISAPP')
            ->where('status','!=','CAN')
            ->whereNull('deleted_at')
            ->count();

            $approvedMethod = Method::where('status','OK')
            ->whereNull('deleted_at')
            ->count();

            $pendingMachine = Machine::where('status','!=','OK')
            ->where('status','!=','DIS')
            ->where('status','!=','EXDISAPP')
            ->where('status','!=','CAN')
            ->whereNull('deleted_at')
            ->count();

            $approvedMachine = Machine::where('status','OK')
            ->whereNull('deleted_at')
            ->count();

            $pendingEnvironment = Environment::where('approval_status','!=','OK')
            ->where('status','!=','DIS')
            ->where('status','!=','EXDISAPP')
            ->where('status','!=','CAN')
            ->whereNull('deleted_at')
            ->count();

            $approvedEnvironment = Environment::where('approval_status','OK')
            ->whereNull('deleted_at')
            ->count();

            return response()->json([
                'isSuccess' => 'true',
                'ecrApproval' => $ecrApproval,
                'manApproval' => $manApproval,
                'materialApproval' => $materialApproval,
                'machineApproval' => $machineApproval,
                'methodApproval' => $methodApproval,
                'pmiApproval' => $relationshipCounts,
                'pendingEcr' => $pendingEcr,
                'approvedEcr' => $approvedEcr,
                'pendingMan' => $pendingMan,
                'approvedMan' => $approvedMan,
                'pendingMaterial' => $pendingMaterial,
                'approvedMaterial' => $approvedMaterial,
                'pendingMethod' => $pendingMethod,
                'approvedMethod' => $approvedMethod,
                'pendingMachine' => $pendingMachine,
                'approvedMachine' => $approvedMachine,
                'pendingEnvironment' => $pendingEnvironment,
                'approvedEnvironment' => $approvedEnvironment,
            ]);
        } catch (Exception $e) {
            throw $e;
        }
    }
    public function getBeforeAfterRefByEcrsId(Request $request){
        try {
            $conditions = [
                'ecrs_id' => decrypt($request->ecrsId)
            ];
            $data = $this->resourceInterface->readCustomEloquent(BeforeAfterFileStorage::class,[
                'ecrs_id',
                'original_filename_before',
                'original_filename_after',
            ],[],$conditions);
            $beforeAfterRefByEcrsId = $data
            ->first();
            if ( filled($beforeAfterRefByEcrsId) ){
                $arrMethodRefResponse = [
                    'originalFilenameBefore'=> explode(' | ',$beforeAfterRefByEcrsId->original_filename_before),
                    'originalFilenameAfter'=> explode(' | ',$beforeAfterRefByEcrsId->original_filename_after),
                    'ecrsId'=> encrypt($beforeAfterRefByEcrsId->ecrs_id),
                ];
            }
            return response()->json(['isSuccess' => 'true' ,array_merge($arrMethodRefResponse??[],$arrExternalDispoResponse??[])]);
        } catch (Exception $e) {
            throw $e;
        }
    }
    public function viewBeforeAfterRefByEcrsId(Request $request){
        try {
         $data = $this->resourceInterface->readCustomEloquent(BeforeAfterFileStorage::class,[
                'ecrs_id',
                'original_filename_before',
                'filtered_document_name_before',
                'original_filename_after',
                'filtered_document_name_after',
                'file_path',
            ],[],[
                'ecrs_id' => decrypt($request->ecrsId),
            ]);
           $beforeAfterRefByEcrsId = $data
            ->first();
   
            if( filled($beforeAfterRefByEcrsId) ){
                $ecrsId = $beforeAfterRefByEcrsId->ecrs_id;
                if ($request->imageType === "before"){
                   $beforeAfterRefByEcrsId->filtered_document_name_before;
                   $arrFilteredDocumentName = explode(' | ' ,$beforeAfterRefByEcrsId->filtered_document_name_before);
                   $selectedFilteredDocumentName =  $arrFilteredDocumentName[$request->index];
                   $filePathWithEcrsId = $beforeAfterRefByEcrsId->file_path."/".$ecrsId."/".$request->imageType."/".$selectedFilteredDocumentName;
                   $filePath = "app/public/".$filePathWithEcrsId."";
                }
                if ($request->imageType === "after"){
                   $arrFilteredDocumentName = explode(' | ' ,$beforeAfterRefByEcrsId->filtered_document_name_after);
                    $selectedFilteredDocumentName =  $arrFilteredDocumentName[$request->index];
                    $filePathWithEcrsId = $beforeAfterRefByEcrsId->file_path."/".$ecrsId."/". "$request->imageType"."/".$selectedFilteredDocumentName;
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
    public function getDisposition(Request $request){
        try {
            $externalDisposition = $this->resourceInterface->readCustomEloquent(ExternalDisposition::class,[],[],[
                'ecrs_id' => $request->ecrsId
            ])->first();
            return response()->json([
                'isSuccess' => 'true',
                'externalDisposition' => $externalDisposition ?? [],
            ]);
        } catch (Exception $e) {
            throw $e;
        }
    }

}
