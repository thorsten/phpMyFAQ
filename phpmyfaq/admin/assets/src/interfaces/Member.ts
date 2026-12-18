export interface Member {
  user_id: string;
  login: string;
  /** Whether the acting user may take the member out of the group; absent from older servers. */
  removable?: boolean;
}
