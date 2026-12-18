<?php

namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, Notifiable;

    protected $fillable = [
        'uuid', 'nom', 'prenom', 'email', 'telephone',
        'role', 'password', 'token', 'token_expires_at', 'actif', 'agence_id',
    ];

    protected $hidden = ['password', 'token'];

    protected $casts = [
        'token_expires_at' => 'datetime',
        'actif' => 'boolean',
    ];

    public function debiteurs() { return $this->hasMany(Debiteur::class, 'agent_id'); }
    public function employe() { return $this->hasOne(\App\Models\Employe::class, 'user_id'); }

    protected static function booted(): void
    {
        static::created(function (User $user) {
            if (!in_array($user->role, ['agent', 'chef_agence'], true)) return;
            \App\Models\Employe::firstOrCreate(
                ['user_id' => $user->id],
                [
                    'uuid' => (string) \Illuminate\Support\Str::uuid(),
                    'poste' => $user->role === 'chef_agence' ? "Chef d'agence" : 'Agent de terrain',
                    'date_embauche' => now()->toDateString(),
                    'salaire_base' => 0,
                    'mode_calcul' => 'journalier',
                ]
            );
        });
    }
    public function ventes() { return $this->hasMany(Vente::class, 'agent_id'); }
    public function recouvrements() { return $this->hasMany(Recouvrement::class, 'agent_id'); }
    public function permissions() { return $this->hasMany(Permission::class); }
    public function isGerante(): bool { return $this->role === 'gerante'; }
    public function isChefAgence(): bool { return $this->role === 'chef_agence'; }
    public function isAgent(): bool { return $this->role === 'agent'; }
}
