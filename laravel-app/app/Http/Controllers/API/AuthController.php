<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Requests\User\ChangePasswordRequest;
use App\Http\Requests\User\SendResetPasswordEmailRequest;
use App\Http\Requests\User\SendVerificationEmailRequest;
use App\Http\Requests\User\SetNewPasswordRequest;
use App\Http\Requests\User\SigninRequest;
use App\Http\Requests\User\SignupRequest;
use App\Http\Resources\User\UserResource;
use App\Http\Requests\User\UpdateProfileImageRequest;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;
use Intervention\Image\ImageManager;
use Intervention\Image\Drivers\Gd\Driver;

class AuthController extends Controller
{
    function signup(SignupRequest $request)
    {
        $user = User::create([
            'name' => $request->name,
            'email' => $request->email,
            'password' => $request->password,
        ]);

        $user->sendEmailVerificationNotification($request->callback_url);

        return response([
            'message' => 'User signed up.',
            'user' => new UserResource($user)
        ], 201);
    }

    function signin(Request $request)
    {
        $user = User::where('email', $request->email)->first();

        if (!$user) {
            throw ValidationException::withMessages([
                'email' => 'No account found with that email address.',
            ]);
        }

        if (!$user->hasVerifiedEmail()) {
            throw ValidationException::withMessages([
                'email' => 'Email is not verified.',
            ]);
        }

        if (!Hash::check($request->password, $user->password)) {
            throw ValidationException::withMessages([
                'password' => 'Password does not match.',
            ]);
        }

        $token = $user->createToken('auth_token')->plainTextToken;

        return response([
            'message' => 'User signed in.',
            'user' => new UserResource($user),
            'token' => $token
        ], 200);
    }

    function signout(Request $request)
    {
        $user = $request->user();

        // option 1
        $user->currentAccessToken()->delete();

        // option 2
        // $currentToken = $user->currentAccessToken();
        // $user->tokens()->where('id', $currentToken->id)->delete();

        return response([
            'message' => 'User signed out.'
        ], 200);
    }

    function verify(Request $request)
    {
        return response([
            'message' => 'Token is valid.',
            'user' => new UserResource($request->user())
        ], 200);
    }

    function verifyEmail(Request $request)
    {
        $user = User::findOrFail($request->route('id'));

        if ($user->hasVerifiedEmail()) {
            throw ValidationException::withMessages([
                'email' => 'Email is already verified.',
            ]);
        }

        $user->markEmailAsVerified();

        return response([
            'message' => 'Email verified successfully.'
        ], 200);
    }

    function sendVerificationEmail(SendVerificationEmailRequest $request)
    {
        $user = User::where('email', $request->email)->first();

        if ($user->hasVerifiedEmail()) {
            throw ValidationException::withMessages([
                'email' => 'Email is already verified.',
            ]);
        }

        $user->sendEmailVerificationNotification($request->callback_url);

        return response([
            'message' => 'Verification email resent.'
        ], 200);
    }

    function sendResetPasswordEmail(SendResetPasswordEmailRequest $request)
    {
        $status = Password::sendResetLink(
            ['email' => $request->email],
            function ($user, $token) use ($request) {
                $user->sendPasswordResetNotification($token, $request->callback_url);
            }
        );

        if ($status === Password::RESET_LINK_SENT) {
            return response([
                'message' => 'Password reset link sent to your email'
            ], 200);
        }

        return response([
            'message' => 'Password reset link sent to your email'
        ], 200);
    }

    function setNewPassword(SetNewPasswordRequest $request)
    {
        $status = Password::reset(
            [
                'token' => $request->token,
                'email' => $request->email,
                'password' => $request->password,
                'password_confirmation' => $request->password_confirmation
            ],
            function ($user, $password) {
                $user->password = $password;
                $user->save();
                $user->tokens()->delete();
            }
        );

        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages([
                'password' => [__($status)],
            ]);
        }

        return response([
            'message' => 'Password has been reset successfully.'
        ], 200);
    }

    function changePassword(ChangePasswordRequest $request)
    {
        $user = $request->user();

        if (!Hash::check($request->current_password, $user->password)) {
            throw ValidationException::withMessages([
                'current_password' => 'Current password does not match.',
            ]);
        }

        if($request->current_password === $request->new_password){
            throw ValidationException::withMessages([
                'new_password' => 'New password cannot be the same as the current password.',
            ]);
        }
        $user->password = $request->new_password;
        $user->save();
        $user->tokens()->delete();

        return response([
            'message' => 'Password has been changed successfully.'
        ], 200);
    }

    function updateProfileImage(UpdateProfileImageRequest $request)
    {
        $user = $request->user();
        $oldImage = $user->getRawOriginal('profile_image');
        $oldThumbnail = $user->getRawOriginal('profile_thumbnail');
        $newImageFile = $request->file('profile_image');

        // disk to store images
        $disk = Storage::disk('public');
        // image manager instance for handling image operations
        $imageManage = new ImageManager(new Driver());
        $imagePath = 'profile_images/';
        $thumbnailPath = 'profile_images/thumbnails/';

        try {

            $imageSource = $newImageFile->getRealPath();
            if (!$imageSource) {
                throw ValidationException::withMessages([
                    'profile_image' => 'Invalid profile image uploaded.',
                ]);
            }

            $imageData = $imageManage->decodePath($imageSource);
            if (!$imageData) {
                throw ValidationException::withMessages([
                    'profile_image' => 'Failed to decode profile image.',
                ]);
            }
            // get the file extension and generate a unique filename
            $extension = $newImageFile->guessExtension() ?? $newImageFile->extension();
            $filename = Str::uuid() . '.' . $extension;
            $isLandscapeOrSquare = $imageData->width() >= $imageData->height();

            // encode the image using the determined file extension and store it on the disk
            $encodedImage = $imageData->encodeUsingFileExtension($extension);
            $imagePath = $imagePath . $filename;
            $disk->put($imagePath, (string) $encodedImage);


            $thumbnailSize = 512;
            $thumbnail = $imageData->scaleDown(
                width: $isLandscapeOrSquare ? $thumbnailSize : null,
                height: $isLandscapeOrSquare ? null : $thumbnailSize
            );

            $encodedThumbnail = $thumbnail->encodeUsingFileExtension($extension);
            $thumbnailPath = $thumbnailPath . $filename;
            $disk->put($thumbnailPath, (string) $encodedThumbnail);

            $user->profile_image = $imagePath;
            $user->profile_thumbnail = $thumbnailPath;
            $user->save();

        } catch (Throwable $e) {
            // Save failed - delete the newly stored file so no orphan is left.
            if (!is_null($imagePath) && $disk->exists($imagePath)) {
                $disk->delete($imagePath);
            }
            if (!is_null($thumbnailPath) && $disk->exists($thumbnailPath)) {
                $disk->delete($thumbnailPath);
            }
            throw $e;
        }

        // Save succeeded — safe to delete the old file now.
        if (!is_null($oldImage) && $disk->exists($oldImage)) {
            $disk->delete($oldImage);
        }
        if (!is_null($oldThumbnail) && $disk->exists($oldThumbnail)) {
            $disk->delete($oldThumbnail);
        }

        return response([
            'message' => 'User profile image updated successfully.',
            'profile_image' => $user->profile_image,
            'profile_thumbnail' => $user->profile_thumbnail,
        ], 200);
    }

    function deleteProfileImage(Request $request)
    {
        $user = $request->user();
        $oldImage = $user->getRawOriginal('profile_image');
        $oldThumbnail = $user->getRawOriginal('profile_thumbnail');

        // disk to store images
        $disk = Storage::disk('public');

        // delete the old image and thumbnail if they exist
        if (!is_null($oldImage) && $disk->exists($oldImage)) {
            $disk->delete($oldImage);
        }
        if (!is_null($oldThumbnail) && $disk->exists($oldThumbnail)) {
            $disk->delete($oldThumbnail);
        }

        // set the profile image and thumbnail to null
        $user->profile_image = null;
        $user->profile_thumbnail = null;
        $user->save();

        return response([
            'message' => 'User profile image deleted successfully.',
            'profile_image' => null,
            'profile_thumbnail' => null,
        ], 200);
    }
}