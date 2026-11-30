/**
 * Typed fixtures for the investigations tests: complete records as the API returns them
 * (modules/investigations/backend), with per-test overrides.
 */
import type {
  GraphData,
  Investigation,
  InvestigationConnection,
  InvestigationDrawing,
  InvestigationNode,
  InvestigationStatistics,
  TimelineData,
} from '../types';

const STAMP = '2024-01-01T00:00:00Z';

export const makeInvestigation = (over: Partial<Investigation> = {}): Investigation => ({
  record_id: 'inv-1',
  partition_id: 'partition-1',
  created_by: 'user-1',
  updated_by: null,
  created_at: STAMP,
  updated_at: STAMP,
  is_public: false,
  title: 'Test Investigation',
  description: 'A test investigation',
  status: 'open',
  priority: 'medium',
  case_number: 'CASE-001',
  start_date: null,
  end_date: null,
  due_date: null,
  canvas_state: null,
  default_layout: 'freeform',
  lead_investigator_id: null,
  lead_investigator_name: null,
  case_type: null,
  jurisdiction: null,
  location: null,
  agency: null,
  is_confidential: false,
  is_sensitive: false,
  access_level: null,
  tags: null,
  related_cases: null,
  nodes: [],
  connections: [],
  drawings: [],
  ...over,
});

export const makeNode = (over: Partial<InvestigationNode> = {}): InvestigationNode => ({
  record_id: 'node-1',
  partition_id: 'partition-1',
  investigation_id: 'inv-1',
  entity_type: 'person',
  entity_id: 'person-1',
  x: 100,
  y: 100,
  width: 200,
  height: 80,
  z_index: 0,
  style: null,
  label_override: null,
  notes: null,
  tags: null,
  is_pinned: false,
  is_collapsed: false,
  created_at: STAMP,
  updated_at: STAMP,
  ...over,
});

export const makeConnection = (over: Partial<InvestigationConnection> = {}): InvestigationConnection => ({
  record_id: 'conn-1',
  partition_id: 'partition-1',
  investigation_id: 'inv-1',
  from_node_id: 'node-1',
  to_node_id: 'node-2',
  from_side: 'right',
  to_side: 'left',
  style: 'solid',
  path_type: 'curved',
  color: '#6366f1',
  thickness: 2,
  arrow_type: 'forward',
  relationship_type: null,
  relationship_label: null,
  sentiment: null,
  weight: null,
  notes: null,
  created_at: STAMP,
  updated_at: STAMP,
  ...over,
});

export const makeDrawing = (over: Partial<InvestigationDrawing> = {}): InvestigationDrawing => ({
  record_id: 'draw-1',
  partition_id: 'partition-1',
  investigation_id: 'inv-1',
  tool: 'pencil',
  points: [{ x: 0, y: 0 }, { x: 100, y: 100 }],
  color: '#ef4444',
  size: 4,
  line_style: null,
  thickness: 4,
  arrow_type: null,
  text: null,
  z_index: 0,
  bounds: { left: 0, top: 0, right: 100, bottom: 100, width: 100, height: 100 },
  created_at: STAMP,
  updated_at: STAMP,
  ...over,
});

/** GET /investigations/{id}/graph */
export const makeGraph = (over: Partial<GraphData> = {}): GraphData => {
  const nodes = over.nodes ?? [];
  const connections = over.connections ?? [];
  const drawings = over.drawings ?? [];
  return {
    canvas_state: null,
    bounds: { left: 0, top: 0, right: 0, bottom: 0, width: 0, height: 0 },
    counts: { nodes: nodes.length, connections: connections.length, drawings: drawings.length },
    ...over,
    nodes,
    connections,
    drawings,
  };
};

/** GET /investigations/{id}/timeline (TimelineService::getTimeline) */
export const makeTimeline = (over: Partial<TimelineData> = {}): TimelineData => ({
  events: [],
  count: 0,
  date_range: { min: null, max: null, span_days: 0 },
  ...over,
});

/** GET /investigations/stats (InvestigationsPlugin::getStatistics) */
export const makeInvestigationStatistics = (
  over: Partial<InvestigationStatistics> = {},
): InvestigationStatistics => ({
  total: 10,
  total_investigations: 10,
  by_status: { open: 5, active: 5, in_progress: 0, on_hold: 0, closed: 3, archived: 2 },
  open_investigations: 5,
  in_progress_investigations: 0,
  on_hold_investigations: 0,
  closed_investigations: 3,
  archived_investigations: 2,
  by_priority: { high: 3, medium: 4, low: 3 },
  total_nodes: 0,
  total_connections: 0,
  public_investigations: 0,
  private_investigations: 10,
  ...over,
});
