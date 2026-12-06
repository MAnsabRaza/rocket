<?php
namespace Tests\FlinkISOHelpers;

use App\Models\Permission;
use App\Models\Role;
use App\Models\Section;
use App\User;
use Illuminate\Support\Facades\DB;

/** Creates capability-based actors and M11 department/process scope assignments. */
class RecordScopeHelper
{
    public static function grant(User $user, array $abilities): User
    {
        $role=Role::firstOrCreate(['name'=>'flinkiso_test_'.$user->getKey()],['caption'=>'FlinkISO test role','users_count'=>0,'is_admin'=>0,'created_at'=>time()]);
        $user->forceFill(['role_id'=>$role->id,'role_name'=>$role->name])->save();
        foreach (array_unique($abilities) as $name) {
            $section=Section::firstOrCreate(['name'=>$name],['caption'=>$name,'type'=>'admin']);
            Permission::updateOrCreate(['role_id'=>$role->id,'section_id'=>$section->id],['allow'=>true]);
        }
        $user->unsetRelation('role');
        return $user->refresh();
    }

    public static function assign(User $user, string $type, string $ref): void
    {
        DB::table('iso_record_scope_assignments')->updateOrInsert(['user_id'=>$user->getAuthIdentifier(),'scope_type'=>$type,'scope_ref'=>$ref],['created_at'=>now(),'updated_at'=>now()]);
    }
}
