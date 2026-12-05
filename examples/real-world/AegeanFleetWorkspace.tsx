import React from 'react';

interface FleetOverviewProps {
  kpis: {
    activeYachts: number;
    gocekBerths: number;
    bodrumBerths: number;
  };
  marinaFilter: string;
}

/**
 * Consumes window.ReactWorkspaceRuntime so the module bundle stays tiny
 * and shares the exact ProcessWire React 19 + Inertia v3 runtime.
 */
export function AegeanFleetOverview({ kpis }: FleetOverviewProps) {
  const runtime = (window as unknown as { ReactWorkspaceRuntime?: any }).ReactWorkspaceRuntime;
  const Card = runtime?.ui?.Card;

  if (!Card) {
    return (
      <div className="rw-page">
        <h1>Aegean Fleet Operations</h1>
        <p>Active Yachts: {kpis.activeYachts} (Gocek: {kpis.gocekBerths}, Bodrum: {kpis.bodrumBerths})</p>
      </div>
    );
  }

  return (
    <div className="rw-grid rw-grid-cols-3 rw-gap-4">
      <Card title="Active Yachts" value={String(kpis.activeYachts)} />
      <Card title="Gocek Berths" value={String(kpis.gocekBerths)} />
      <Card title="Bodrum Berths" value={String(kpis.bodrumBerths)} />
    </div>
  );
}
