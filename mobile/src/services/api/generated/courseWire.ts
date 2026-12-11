export type paths = Record<string, never>;
export type webhooks = Record<string, never>;
export interface components {
  schemas: {
    CourseTag: {
      id?: unknown;
      name_ar?: unknown;
      name_en?: unknown;
      show_on_home?: unknown;
      home_order?: unknown;
    } & {
      [key: string]: unknown;
    };
    CourseResume: {
      available?: unknown;
      lesson_id?: unknown;
      lesson_title?: unknown;
      position_seconds?: unknown;
      duration_seconds?: unknown;
      progress_percentage?: unknown;
      watched_at?: unknown;
      observed_at_ms?: unknown;
    } & {
      [key: string]: unknown;
    };
    CourseSection: {
      content?: {
        [key: string]: unknown;
      };
    } & {
      [key: string]: unknown;
    };
    CourseModule: {
      sections?: components['schemas']['CourseSection'][];
    } & {
      [key: string]: unknown;
    };
    CourseAccessPlan: {
      [key: string]: unknown;
    };
    CourseTeacher: {
      name?: unknown;
      bio?: unknown;
      job_title?: unknown;
      image?: unknown;
    } & {
      [key: string]: unknown;
    };
    Course: {
      access_type?: unknown;
      tags?: components['schemas']['CourseTag'][];
      resume?: components['schemas']['CourseResume'];
      next_section?: {
        [key: string]: unknown;
      } | null;
      modules?: components['schemas']['CourseModule'][];
      teachers?: components['schemas']['CourseTeacher'][];
      access_plans?: components['schemas']['CourseAccessPlan'][];
      metadata?: {
        [key: string]: unknown;
      };
      catalog_badge?: {
        [key: string]: unknown;
      };
      rating_eligibility?: {
        [key: string]: unknown;
      };
      user_rating?: {
        [key: string]: unknown;
      };
    } & {
      [key: string]: unknown;
    };
  };
  responses: never;
  parameters: never;
  requestBodies: never;
  headers: never;
  pathItems: never;
}
export type $defs = Record<string, never>;
export type operations = Record<string, never>;
