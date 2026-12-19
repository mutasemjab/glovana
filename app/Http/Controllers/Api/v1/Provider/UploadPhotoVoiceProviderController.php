<?php

namespace App\Http\Controllers\Api\v1\Provider;

use App\Http\Controllers\Controller;
use App\Models\UploadPhotoVoice;
use Illuminate\Http\Request;


class UploadPhotoVoiceProviderController extends Controller
{
   public function index()
    {
        $providerId = auth()->user()->id;
        $data = UploadPhotoVoice::where('provider_id', $providerId)->get();
    
        return response()->json(['data' => $data]);
    }
    
    public function store(Request $request)
    {
        $uploadPhoto = new UploadPhotoVoice();
        
        // Associate the upload with the authenticated user
        $uploadPhoto->provider_id = auth()->user()->id;
        
        if ($request->hasFile('photo')) {
            return response()->json(['message' => 'Chat photos are disabled'], 422);
        }
        $request->validate(['voice' => 'required|file|mimetypes:audio/*,video/mp4,application/ogg']);

        // Handle voice upload
        if ($request->hasFile('voice')) {
            $voice_path = uploadImage('assets/admin/uploads', $request->file('voice'));
            $uploadPhoto->voice = $voice_path;
        }
    
        if ($uploadPhoto->save()) {
            return response()->json(['message' => 'Upload Successfully', 'data' => $uploadPhoto]);
        } else {
            return response()->json(['error' => 'Something went wrong']);
        }
    }

}
