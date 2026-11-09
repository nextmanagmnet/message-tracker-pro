import { lazy } from "react";
import { Route, Routes } from "react-router-dom";

const StudioHome = lazy(() => import("./StudioHome"));
const Setup = lazy(() => import("./Setup"));
const Brand = lazy(() => import("./Brand"));

// Every Studio page is a route here, under /studio.
const StudioRoutes = () => (
  <Routes>
    <Route index element={<StudioHome />} />
    <Route path="setup" element={<Setup />} />
    <Route path="brand" element={<Brand />} />
  </Routes>
);

export default StudioRoutes;
