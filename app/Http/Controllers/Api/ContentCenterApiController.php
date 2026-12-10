<?php
namespace App\Http\Controllers\Api;
use App\Http\Controllers\Controller;
use App\Services\PostInteractionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
class ContentCenterApiController extends Controller
{
    public function overview()
    {
        $since = now()->subDays(30); $data = [];
        foreach (['posts','post_comments','reels','reel_comments'] as $t)
            $data['totals'][$t] = ['all'=>DB::table($t)->count(), 'month'=>DB::table($t)->where('created_at','>=',$since)->count()];
        $data['authors'] = DB::table('posts as p')->join('users as u','u.id','=','p.user_id')->whereNull('p.deleted_at')->where('p.created_at','>=',$since)
            ->groupBy('u.id','u.email')->orderByDesc('total')->limit(10)->get(['u.id','u.email',DB::raw('count(*) as total')]);
        $data['comments'] = DB::table('post_comments')->whereNull('deleted_at')->orderByDesc('id')->limit(30)->get(['id','user_id','body','created_at']);
        $data['bans'] = DB::table('publish_bans')->orderByDesc('id')->get();
        return $this->apiSuccess($data, 'OK');
    }
    public function ban(Request $r)
    {
        $d = $r->validate(['user_id'=>'nullable|integer|exists:users,id|required_without:role','role'=>'nullable|string|exists:roles,slug',
            'scope'=>'required|in:all,post,comment,reel','days'=>'nullable|integer|min:1|max:3650','reason'=>'nullable|string|max:255']);
        DB::table('publish_bans')->insert(['user_id'=>$d['user_id']??null,'role'=>empty($d['user_id'])?$d['role']:null,'scope'=>$d['scope'],
            'until'=>empty($d['days'])?null:now()->addDays((int)$d['days']),'reason'=>$d['reason']??null,
            'created_by'=>(int)$r->attributes->get('uip_user_id'),'created_at'=>now(),'updated_at'=>now()]);
        return $this->apiSuccess(null, 'Saved');
    }
    public function toggleCommentBlock(Request $r, $id)
    {
        $uid = (int) $r->attributes->get('uip_user_id');
        $c = DB::table('reel_comments as c')->join('reels as r','r.id','=','c.reel_id')->where('c.id',$id)->first(['c.user_id as author','r.user_id as owner']);
        if (!$c || (int)$c->owner !== $uid || (int)$c->author === $uid) return $this->apiError('Only the reel owner can block this person.', null, 403);
        $q = DB::table('reel_comment_blocks')->where('owner_id',$uid)->where('user_id',$c->author);
        $blocked = !$q->exists();
        $blocked ? DB::table('reel_comment_blocks')->insert(['owner_id'=>$uid,'user_id'=>$c->author]) : $q->delete();
        return $this->apiSuccess(['blocked'=>$blocked], 'OK');
    }
    public function unban($id) { DB::table('publish_bans')->where('id',$id)->delete(); return $this->apiSuccess(null,'Removed'); }
    public function deleteComment(Request $r, $id, PostInteractionService $s)
    {
        try { $s->deleteComment((int)$r->attributes->get('uip_user_id'), (int)$id); }
        catch (\RuntimeException $e) { return $this->apiError($e->getMessage(), null, 400); }
        return $this->apiSuccess(null,'Deleted');
    }
}
