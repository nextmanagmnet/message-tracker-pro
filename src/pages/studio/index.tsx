import { lazy } from "react";
import { Route, Routes } from "react-router-dom";

const StudioHome = lazy(() => import("./StudioHome"));
const Setup = lazy(() => import("./Setup"));
const Brand = lazy(() => import("./Brand"));

const Week = lazy(() => import("./Week"));
const Calendar = lazy(() => import("./Calendar"));
const Create = lazy(() => import("./Create"));
const Library = lazy(() => import("./Library"));
const Results = lazy(() => import("./Results"));
const Accounts = lazy(() => import("./Accounts"));
const Plan = lazy(() => import("./Plan"));
const Campaigns = lazy(() => import("./Campaigns"));

// Every Studio page is a route here, under /studio.
const StudioRoutes = () => (
  <Routes>
    <Route index element={<StudioHome />} />
    <Route path="setup" element={<Setup />} />
    <Route path="brand" element={<Brand />} />
    <Route path="week" element={<Week />} />
    <Route path="calendar" element={<Calendar />} />
    <Route path="create" element={<Create />} />
    <Route path="library" element={<Library />} />
    <Route path="results" element={<Results />} />
    <Route path="accounts" element={<Accounts />} />
    <Route path="campaigns" element={<Campaigns />} />
    <Route path="plan" element={<Plan />} />
  </Routes>
);

export default StudioRoutes;
