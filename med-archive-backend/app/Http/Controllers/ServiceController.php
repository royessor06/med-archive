<?php

namespace App\Http\Controllers;

use App\Models\Service;
use App\Models\Patient;
use App\Models\User;
use App\Models\Role;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class ServiceController extends Controller
{
    private function success($data = null, string $message = 'OK', int $status = Response::HTTP_OK)
    {
        return response()->json([
            'success' => true,
            'data' => $data,
            'message' => $message,
        ], $status);
    }

    private function error(string $message, int $status, $data = null)
    {
        return response()->json([
            'success' => false,
            'data' => $data,
            'message' => $message,
        ], $status);
    }

    private function canReadServices(Request $request): bool
    {
        $user = $request->user();
        return $user?->isAdmin() || $user?->isEtablissement() || $user?->isMedecin() || $user?->isService();
    }

    private function canManageServices(Request $request): bool
    {
        $user = $request->user();
        return $user?->isAdmin() || $user?->isEtablissement() || $user?->isService();
    }

    private function scopeForUser(Request $request)
    {
        $user = $request->user();
        $query = Service::with('etablissement');

        if ($request->filled('etablissement_id')) {
            return $query->where('etablissement_id', $request->etablissement_id);
        }

        if ($user?->isAdmin()) {
            return $query;
        }

        if ($user?->isEtablissement()) {
            return $query->where('etablissement_id', $user->id);
        }

        if ($user?->isMedecin() && $user->medecin?->etablissement_id) {
            return $query->where('etablissement_id', $user->medecin->etablissement_id);
        }

        if ($user?->isService() && $user->service?->etablissement_id) {
            return $query->where('etablissement_id', $user->service->etablissement_id);
        }

        return $query->whereRaw('1 = 0');
    }

    public function index(Request $request)
    {
        if (!$this->canReadServices($request)) {
            return $this->error('Accès refusé', Response::HTTP_FORBIDDEN);
        }

        $services = $this->scopeForUser($request)->paginate($request->get('per_page', 25));

        return $this->success($services, 'Services récupérés avec succès');
    }

    public function mesPatients(Request $request)
    {
        $user = $request->user();

        if (!$user?->isService() || !$user->service) {
            return $this->error('Accès réservé au service connecté', Response::HTTP_FORBIDDEN);
        }

        $patients = Patient::with(['user', 'dossier'])
            ->where(function ($patientQuery) use ($user) {
                $patientQuery->where('service_id', $user->service->id)
                    ->orWhereHas('consultations', function ($query) use ($user) {
                        $query->where('service_id', $user->service->id);
                    });
            })
            ->paginate($request->get('per_page', 15));

        return $this->success($patients, 'Patients du service récupérés avec succès');
    }

    public function current(Request $request)
    {
        $user = $request->user();

        if (!$user?->isService() || !$user->service) {
            return $this->error('Accès réservé au service connecté', Response::HTTP_FORBIDDEN);
        }

        return $this->success(
            $user->service->load(['etablissement', 'user']),
            'Service connecté récupéré avec succès'
        );
    }

    public function updateCurrent(Request $request)
    {
        $user = $request->user();

        if (!$user?->isService() || !$user->service) {
            return $this->error('Accès réservé au service connecté', Response::HTTP_FORBIDDEN);
        }

        $data = $request->validate([
            'nom' => 'sometimes|string|max:255',
            'description' => 'nullable|string',
            'est_actif' => 'boolean',
            'specialite_id' => 'sometimes|exists:specialites,id',
            'tarif_patient_simple' => 'nullable|numeric|min:0',
            'tarif_patient_assure' => 'nullable|numeric|min:0',
        ]);

        $user->service->update($data);

        return $this->success(
            $user->service->fresh(['etablissement', 'user']),
            'Paramètres du service mis à jour avec succès'
        );
    }

    public function store(Request $request)
    {
        if (!$this->canManageServices($request)) {
            return $this->error('Seuls les administrateurs et responsables d’établissement peuvent créer un service', Response::HTTP_FORBIDDEN);
        }

        $rules = [
            'nom' => 'required|string|max:255',
            'description' => 'nullable|string',
            'est_actif' => 'boolean',
            'tarif_patient_simple' => 'nullable|numeric|min:0',
            'tarif_patient_assure' => 'nullable|numeric|min:0',
            'specialite_id' => 'nullable|exists:specialites,id',
            'email' => 'nullable|email|unique:users,email',
            'password' => 'nullable|string|min:6',
        ];

        if ($request->user()->isAdmin()) {
            $rules['etablissement_id'] = 'required|exists:users,id';
        }

        $data = $request->validate($rules);

        if ($request->user()->isEtablissement()) {
            $data['etablissement_id'] = $request->user()->id;
        }

        // par défaut, un service créé est actif
        if (!array_key_exists('est_actif', $data)) {
            $data['est_actif'] = true;
        }

        DB::beginTransaction();
        try {
            $createdUser = null;
            $plainPassword = null;

            if (!empty($data['email'])) {
                // Créer un user de type Service
                $roleService = Role::where('nom', 'Service')->first();
                $plainPassword = $data['password'] ?? Str::password(12);

                $createdUser = User::create([
                    'name' => $data['nom'],
                    'email' => $data['email'],
                    'password' => Hash::make($plainPassword),
                    'telephone' => $request->input('telephone') ?? null,
                    'adresse' => $request->input('adresse') ?? null,
                    'role_id' => $roleService?->id ?? null,
                    'etablissement_id' => $data['etablissement_id'] ?? null,
                    'statut' => 'actif',
                    'must_change_password' => true,
                    'temporary_password_expires_at' => now()->addDay(),
                ]);
            }

            $serviceData = $data;
            if ($createdUser) {
                $serviceData['user_id'] = $createdUser->id;
            }

            $service = Service::create($serviceData)->load('etablissement');

            DB::commit();

            // Envoyer l'email avec les identifiants si nécessaire
            if ($createdUser && $plainPassword) {
                try {
                    Mail::raw(
                        "Bonjour {$createdUser->name},\n\nVotre compte service MedArchive a ete cree.\nEmail: {$createdUser->email}\nMot de passe temporaire: {$plainPassword}\n\nVous devrez modifier ce mot de passe lors de votre premiere connexion.",
                        function ($message) use ($createdUser) {
                            $message->to($createdUser->email)
                                ->subject('Vos identifiants service MedArchive');
                        }
                    );
                } catch (\Throwable $mailException) {
                    // ne pas bloquer la création si l'email échoue
                }
            }

            return $this->success($service, 'Service créé avec succès', Response::HTTP_CREATED);
        } catch (\Exception $e) {
            DB::rollBack();
            return $this->error('Erreur lors de la création: ' . $e->getMessage(), Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    public function show(Request $request, $id)
    {
        $service = $this->scopeForUser($request)->find($id);

        if (!$service) {
            return $this->error('Service non trouvé', Response::HTTP_NOT_FOUND);
        }

        return $this->success($service, 'Service récupéré avec succès');
    }

    public function update(Request $request, $id)
    {
        if (!$this->canManageServices($request)) {
            return $this->error('Seuls les administrateurs et responsables d’établissement peuvent modifier un service', Response::HTTP_FORBIDDEN);
        }

        $service = $this->scopeForUser($request)->find($id);

        if (!$service) {
            return $this->error('Service non trouvé', Response::HTTP_NOT_FOUND);
        }

        if ($request->user()->isService() && (int) $request->user()->service?->id !== (int) $service->id) {
            return $this->error('Vous ne pouvez modifier que votre propre service', Response::HTTP_FORBIDDEN);
        }

        $data = $request->validate([
            'nom' => 'sometimes|string|max:255',
            'description' => 'nullable|string',
            'est_actif' => 'boolean',
            'specialite_id' => 'sometimes|exists:specialites,id',
            'tarif_patient_simple' => 'nullable|numeric|min:0',
            'tarif_patient_assure' => 'nullable|numeric|min:0',
        ]);

        $service->update($data);

        return $this->success($service->fresh('etablissement'), 'Service mis à jour avec succès');
    }

    public function destroy(Request $request, $id)
    {
        if (!$this->canManageServices($request)) {
            return $this->error('Seuls les administrateurs et responsables d’établissement peuvent supprimer un service', Response::HTTP_FORBIDDEN);
        }

        $service = $this->scopeForUser($request)->find($id);

        if (!$service) {
            return $this->error('Service non trouvé', Response::HTTP_NOT_FOUND);
        }

        $service->delete();

        return $this->success(null, 'Service supprimé avec succès');
    }
}
