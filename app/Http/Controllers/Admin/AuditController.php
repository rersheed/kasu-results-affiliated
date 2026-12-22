<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use Illuminate\Http\Request;
use Inertia\Inertia;

class AuditController extends Controller
{
    public function index(Request $request)
    {
        $q = AuditLog::with('user:id,name,role')->latest('id');
        if ($a = $request->string('action')->toString()) {
            $q->where('action', 'like', "$a%");
        }
        if ($e = $request->string('entity')->toString()) {
            $q->where('entity', $e);
        }
        if ($id = $request->integer('entity_id')) {
            $q->where('entity_id', $id);
        }

        return Inertia::render('Admin/Audit/Index', [
            'logs' => $q->paginate(50)->withQueryString(),
            'filters' => $request->only(['action', 'entity', 'entity_id']),
        ]);
    }
}
