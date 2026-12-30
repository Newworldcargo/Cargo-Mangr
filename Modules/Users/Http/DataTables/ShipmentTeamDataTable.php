<?php

namespace Modules\Users\Http\DataTables;

use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Yajra\DataTables\Html\Column;
use Yajra\DataTables\Services\DataTable;

final class ShipmentTeamDataTable extends DataTable
{
    public const STATES = ['approved'=>'Approved','suspended'=>'Suspended','deactivated'=>'Deactivated','web'=>'Web only'];

    public function table(string $app, string $url, array $exports)
    {
        $columns = [
            Column::make('id')->title('#')->addClass('min-tablet')->width(55),
            Column::make('name')->title($app === 'agent' ? 'Agent' : 'Driver')->addClass('all')->responsivePriority(1),
            Column::make('branch')->title('Branch'),
            Column::make('membership')->title($app === 'agent' ? 'Organization' : 'Engagement'),
            Column::make('status')->title('Status')->addClass('min-tablet-p')->responsivePriority(2),
            Column::computed('action')->title(__('view.action'))->addClass('text-center not-export')->responsivePriority(1),
        ];
        return $this->builder()->setTableId('team_members')->columns($columns)
            ->minifiedAjax($url, "data.branch = $('#team_branch').val(); data.status = $('#team_status').val();")
            ->orderBy(0, 'desc')->responsive(true)->autoWidth(false)
            ->parameters(['dom'=>'Brtip','scrollX'=>true,'processing'=>true,'serverSide'=>true,
                'buttons'=>array_map(fn ($type) => ['extend'=>$type,'exportOptions'=>['columns'=>'th:not(.not-export)']], $exports)])
            ->addTableClass('align-middle table-row-dashed fs-6 gy-5');
    }

    /** The caller supplies a branch- and role-scoped query. Only fixed columns are sortable. */
    public function rows(Request $request, Builder $members, string $app, string $url, bool $admin)
    {
        $args = $request->validate([
            'draw'=>'required|integer|min:0','start'=>'required|integer|min:0','length'=>'required|integer|in:10,25,50,75,100,250,500,-1',
            'search.value'=>'nullable|string|max:255','branch'=>'nullable|integer|min:1',
            'status'=>'nullable|in:'.implode(',',array_keys(self::STATES)),
            'order.0.column'=>'sometimes|integer|between:0,5','order.0.dir'=>'sometimes|in:asc,desc',
        ]);
        $members->join('branches as b','b.id','=',$app === 'driver' ? 'd.branch_id' : 'e.branch_id')
            ->addSelect('b.name as branch','e.engagement')
            ->selectRaw("COALESCE(e.team_status, CASE WHEN e.granted=1 THEN 'approved' ELSE 'web' END) AS state");
        $members->selectRaw($app === 'agent' ? "COALESCE(e.partner_organization,'Staff agent') AS membership"
            : "COALESCE(e.engagement,'Not set') AS membership");
        $q = $members->getConnection()->query()->fromSub($members,'roster');
        $total = $q->count();
        if (!empty($args['branch'])) $q->where('branch_id',$args['branch']);
        if (!empty($args['status'])) $q->where('state',$args['status']);
        $term = trim($args['search']['value'] ?? '');
        if ($term !== '') {
            $q->where(function ($group) use ($term) {
                foreach (['name','email','branch','membership','state'] as $field) {
                    $group->orWhere($field,'like','%'.$term.'%');
                }
                if (ctype_digit($term)) $group->orWhere('id',(int) $term);
            });
        }
        $filtered = $q->count();
        $order = $args['order'][0] ?? [];
        $column = ['id','name','branch','membership','state'][$order['column'] ?? 0] ?? 'id';
        $q->orderBy($column,$order['dir'] ?? 'desc')->orderBy('id');
        if ((int) $args['length'] !== -1) $q->offset((int) $args['start'])->limit((int) $args['length']);
        $rows = $q->get()->map(function ($member) use ($url,$app,$admin) {
            $manage = $url.'?member='.$member->id;
            $state = self::STATES[$member->state] ?? 'Inactive';
            $color = ['approved'=>'success','suspended'=>'warning','deactivated'=>'danger'][$member->state] ?? 'secondary';
            return [
                'id'=>(int) $member->id,
                'name'=>view('users::adminLte.pages.users.team_identity', compact('member','manage'))->render(),
                'branch'=>e($member->branch),'membership'=>e(ucfirst($member->membership)),
                'status'=>'<span class="badge badge-'.$color.'">'.$state.'</span>',
                'action'=>view('users::adminLte.pages.users.team_actions',compact('member','manage','app','admin'))->render(),
            ];
        });
        return response()->json(['draw'=>(int) $args['draw'],'recordsTotal'=>$total,'recordsFiltered'=>$filtered,'data'=>$rows])
            ->header('Cache-Control','private, no-store');
    }
}
