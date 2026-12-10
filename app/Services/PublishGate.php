<?php
namespace App\Services;
use Illuminate\Support\Facades\DB;
class PublishGate
{
    /** Throws when the user (or one of their roles) is blocked for post|comment|reel. */
    public static function check(int $uid, string $scope): void
    {
        $roles = DB::table('user_roles as ur')->join('roles as r','r.id','=','ur.role_id')->where('ur.user_id',$uid)->pluck('r.slug')->all();
        $blocked = DB::table('publish_bans')->whereIn('scope',[$scope,'all'])
            ->where(fn($q)=>$q->whereNull('until')->orWhere('until','>',now()))
            ->where(fn($q)=>$q->where('user_id',$uid)->orWhereIn('role',$roles))->exists();
        if ($blocked) throw new \RuntimeException('You are not allowed to publish this right now.');
    }
}
