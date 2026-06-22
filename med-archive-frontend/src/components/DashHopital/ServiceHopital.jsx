import React, { useEffect, useMemo, useState } from "react";
import { servicesApi } from "../../api/serviceApi";
import { getUsers } from "../../api/userApi";
import { getSpecialites } from "../../api/specialiteApi";
import { getCurrentUser } from "../../api/authApi";
import AdminCrudPage, { apiErrorMessage, unwrapList, valueAt } from "../DashAdmin/AdminCrudPage.jsx";

const columns = [
  { key: "nom", label: "Nom du service", className: "table-title-cell" },
  { key: "etablissement.name", label: "Établissement" },
  { key: "description", label: "Description" },
  {
    key: "est_actif",
    label: "Statut",
    render: (row) => (
      <span className={`rdv-status ${row.est_actif ? "done" : "pending"}`}>
        {row.est_actif ? "Actif" : "Inactif"}
      </span>
    ),
  },
];

export default function ServicesHopital() {
  const [etablissements, setEtablissements] = useState([]);
  const [specialites, setSpecialites] = useState([]);
  const [optionsError, setOptionsError] = useState("");
  const [currentUser, setCurrentUser] = useState(null);

  useEffect(() => {
    getUsers({ role: "Responsable Etablissement", per_page: 100 })
      .then((response) => setEtablissements(unwrapList(response).rows))
      .catch((error) => setOptionsError(apiErrorMessage(error)));

    getSpecialites()
      .then((res) => setSpecialites(res.data || []))
      .catch((err) => setOptionsError(apiErrorMessage(err)));

    getCurrentUser()
      .then((res) => setCurrentUser(res.user || res.data?.user || null))
      .catch(() => null);
  }, []);

  const fields = useMemo(() => [
    {
      name: "etablissement_id",
      label: "Établissement",
      type: "select",
      required: true,
      readOnlyOnEdit: true,
      options: etablissements.map((item) => ({ value: item.id, label: item.name })),
      fromRow: (row) => row.etablissement_id || row.etablissement?.id,
      defaultValue: currentUser?.id ?? undefined,
    },
    { name: "nom", label: "Nom du service", required: true, fromRow: (row) => row.nom },
    { name: "description", label: "Description", type: "textarea", fromRow: (row) => row.description },
    { name: "specialite_id", label: "Spécialité", type: "select", fromRow: (row) => row.specialite_id || row.specialite?.id, options: specialites.map(s => ({ value: s.id, label: s.nom })) },
    { name: "email", label: "Email du service (optionnel)", type: "email", placeholder: "email@exemple.com", fromRow: (row) => row.user?.email || '' },
    { name: "password", label: "Mot de passe (laisser vide pour générer)", type: "password" },
  ], [etablissements, specialites, currentUser]);

  const buildPayload = (formData, row, mode) => {
    const payload = {
      nom: formData.nom,
      description: formData.description || null,
      specialite_id: formData.specialite_id || null,
      email: formData.email || null,
      password: formData.password || null,
    };
    if (mode === "create") payload.etablissement_id = formData.etablissement_id;
    return payload;
  };

  return (
    <>
      {optionsError && <div className="alert alert-danger">{optionsError}</div>}
      <AdminCrudPage
        title="Services"
       
        addLabel="Ajouter un service"
        searchPlaceholder="Rechercher par service, établissement, description..."
        columns={columns}
        fields={fields}
        api={servicesApi}
        buildPayload={buildPayload}
        searchableText={(row) => `${row.nom} ${row.description || ""} ${valueAt(row, "etablissement.name", "")}`}
      />
    </>
  );
}
