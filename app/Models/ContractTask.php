<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class ContractTask extends Model { protected $fillable=['contract_id','platform_id','assigned_user_id','is_active','status','completed_at','completed_by','agent_note','agent_note_by','agent_note_at']; protected $casts=['is_active'=>'boolean','completed_at'=>'datetime','agent_note_at'=>'datetime']; public function contract(){return $this->belongsTo(Contract::class);} public function platform(){return $this->belongsTo(Platform::class);} public function assignee(){return $this->belongsTo(User::class,'assigned_user_id');} public function completer(){return $this->belongsTo(User::class,'completed_by');} public function noteAuthor(){return $this->belongsTo(User::class,'agent_note_by');} }
