<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Http\Resources\AdminResource;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use App\Notifications\KycStatusUpdated;

class AdminManagementController extends Controller
{
      //function for showing the admins
    public function index(Request $request)
    {
        $query = Admin::query();
        if(auth('admin')->user()->role === 'super_admin' && $request->has('only_trashed') ){
            $query->onlyTrashed();
        }
        $admins = $query
             ->when($request->search, function ($query, $search){
                $query->where(function($inner) use ($search){
                    $inner->where('name','like',"%{$search}%")
                    ->orWhere('email','like',"%{$search}%")
                    ->orWhere('contact_no', 'like', "%{$search}%");
                });
            })
            ->when($request->status, function ($q,$status){
                $q->where('status', $status);
            })
            ->when($request->kyc_status, function ($q, $kyc_status){
                $q->where('kyc_status', $kyc_status);
            })
            ->latest()->paginate(10);

         
        return AdminResource::collection($admins)->additional([
            'status' => 'success',
            'search_query' => $request->search
        ]);
    }

    //function to view business  license
    public function viewBusinessLicense($id)
    {
        $admin = Admin::findOrFail($id);

        if(!$admin->business_license_path || !Storage::disk('private')->exists($admin->business_license_path)){
            return response()->json(['message'=> 'Business License not found.'], 404);
        }
        return Storage::disk('private')->response($admin->business_license_path);
    }

    //function to  view kyc document
    public function viewDocument($id, $type)
    {   
        $documentMap = [
            'id_proof' => 'id_proof_path',
            'license' => 'business_license_path',
        ];
        if(!isset($documentMap[$type])){
            return response()->json(['message' => 'Invalid document type.'], 404);
        }
        $admin = Admin::findOrFail($id);
        $path = $admin->{$documentMap[$type]};

        if(!$path || !Storage::disk('private')->exists($path)){
            return response()->json(['message' => 'Document not found'], 404);
        }
        $mimeType = Storage::disk('private')->mimeType($path);
        return Storage::disk('private')->response($path, null, [
            'Content-type' => $mimeType, 
            'Content-Disposition' => 'inline'
        ]);

    }

    // function to change kyc status
    public function changeKycStatus(Request $request, $id)
    {
        $request->validate([
            'status' => 'required|in:verified,rejected,pending',
            'reason' => 'required_if:status,rejected|string|max:255|nullable',
        ]);
        $admin = Admin::findOrFail($id);
        $updateData = [
            'kyc_status' => $request->status,
            'kyc_notes' => $request->status === 'rejected' ? $request->reason : null,
        ];

        if($request->status !== 'verified'){
            $updateData['is_verified'] = false;
        }

        foreach($updateData as $key => $value){
            $admin->{$key} = $value;
        }
        $admin->save();
        $admin->notify(new KycStatusUpdated($admin->kyc_status, $admin->kyc_notes));
        return response()->json([
            'status' => 'success',
            'message' => "KYC status updated to {$request->status} successfully.",
            'data' => [
                'admin_id' => $admin->id,
                'kyc_status' => $admin->kyc_status
            ]
        ]);
    }

    // function for Super Admin to approve a pending account
    public function changeStatus(Request $request, $id)
    {   
        $request->validate(['status' => 'required|in:active,pending,suspended']);

        $admin = Admin::find($id);
        if(!$admin){
            return response()->json(['message' => 'Admin account not found'], 404);
        }
        if((int)auth('admin')->id() === (int)$id && $request->status !== 'active'){
            return response()->json(['message' => 'You can not suspend or deactive your own super admin account'],400);
        }
        $admin->status = $request->status;
        if (in_array($request->status, ['pending', 'suspended'])) {
            $admin->is_verified = false;
        }
        if($request->status === 'active' && $admin->email_verified_at === null){
            $admin->email_verified_at = now();
        }
        $admin->save();
        return response()->json([
            'status' => 'success',
            'message' => "Admin {$admin->name} is now {$request->status}.",
            'approved_by' => auth('admin')->user()->name
        ], 200);
    }

    //Delete admin logic Temporarly
    public function deleteAdmin(Request $request,$id = null)
    {
        $currentUser = auth('admin')->user();
        $targetId = $id ?? $currentUser->id;
        $admin = Admin::find($targetId);
        if(!$admin){
            return response()->json(['message' => 'Account not found'], 404);
        }
        
        if($currentUser->role === 'super_admin' && (int)$currentUser->id === (int)$targetId){
            return response()->json(['message' => 'Super admins can not delete themselves'], 403);  
        }

        if($currentUser->role !== 'super_admin' && (int)$currentUser->id !== (int)$targetId){
            return response()->json(['message' => 'Unauthorized. You can not delete other account'], 403);
        }

        $hasActiveOrders = $admin->shops()->whereHas('orders', function ($q) {
            $q->whereIn('status', ['pending', 'processing', 'shipped']);
        })->exists();

        if ($hasActiveOrders) {
            // Take shops offline to prevent new orders
            $admin->shops()->update(['status' => 'inactive']);

            return response()->json([
                'status'  => 'warning',
                'message' => 'Your shop has been taken offline to prevent new orders. However, you still have pending orders to fulfill. You can only delete your account permanently once all active orders are complete or cancelled.'
            ], 400);
        }

        // Put shops offline and soft-delete admin
        $admin->shops()->update(['status' => 'inactive']);
        $admin->delete();

        if((int)$currentUser->id === (int)$targetId){
            $currentUser->tokens()->delete();
            return response()->json([
                'status' => 'success',
                'message' => 'Your account has been deactivated and you have been logged out.'
            ]);
        }
        return response()->json(['status'=> 'success',
                                 'message'=> 'Account moved to trash (soft Deleted) successfully'
            ]);    
    }

    //Delete admin permanently 
    public function forceDeleteAdmin($id){

        $admin = Admin::withTrashed()->find($id);

        if(!$admin){
            return response()->json(['message' => 'Admin not found'], 404);
        } 

        if(auth('admin')->user()->role !== 'super_admin') {
            return response()->json(['message' => 'Only Super Admin can Permanently delete accounts'], 403);
        }
        if ($admin->image && Storage::disk('public')->exists($admin->image)) {
            Storage::disk('public')->delete($admin->image);
        } 
       $filesToDelete = [$admin->image, $admin->id_proof_path];
        foreach ($filesToDelete as $file) {
            if ($file && Storage::disk('private')->exists($file)) {
                Storage::disk('private')->delete($file);
            }
         }

        $admin->forceDelete();
        return response()->json(['message' => 'Admin and associated data  is permanently deleted ']);
    }

    // Restore a soft-deleted admin
    public function restoreAdmin($id){
    
        $admin = Admin::withTrashed()->find($id);
        if (!$admin) {
            return response()->json(['message' => 'Admin not found'], 404);
        }

        if (auth('admin')->user()->role !== 'super_admin') {
            return response()->json(['message' => 'Unauthorized. Only Super Admin can restore accounts'], 403);
        }
        $admin->restore();
        return response()->json([
            'status' => 'success',
            'message' => "Admin {$admin->name} has been restored successfully. Note: Shops remain 'inactive' until manually reactivated.",
            'admin' => new AdminResource($admin)
        ]);
    }


// Super Admin grants or revokes business authorization
    public function changeBusinessAuthorization(Request $request, $id)
    {
        $request->validate([
            'is_verified' => 'required|boolean',
        ]);

        $admin = Admin::findOrFail($id);
        if ($admin->isSuperAdmin()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Business authorization applies to vendor accounts only.',
            ], 422);
        }
        // Authorization can only be granted when account and KYC are approved
        if ($request->boolean('is_verified')) {
            if ($admin->status !== 'active' || $admin->kyc_status !== 'verified') {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Business authorization requires an active account and verified KYC.',
                ], 422);
            }
        }

        $admin->is_verified = $request->boolean('is_verified');
        $admin->save();

        return response()->json([
            'status' => 'success',
            'message' => $admin->is_verified
                ? 'Business authorization granted successfully.'
                : 'Business authorization revoked successfully.',
            'data' => [
                'admin_id' => $admin->id,
                'status' => $admin->status,
                'kyc_status' => $admin->kyc_status,
                'is_verified' => $admin->is_verified,
                'can_manage_business' => $admin->canManageBusiness(),
            ],
        ]);
    }




}